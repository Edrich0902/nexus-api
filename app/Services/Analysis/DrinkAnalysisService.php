<?php

namespace App\Services\Analysis;

use App\Integrations\Gemini\AnalysisInput;
use App\Integrations\Gemini\BaseGeminiAI;
use App\Integrations\Gemini\BeerGeminiAI;
use App\Integrations\Gemini\Exceptions\GeminiException;
use App\Integrations\Gemini\Exceptions\GeminiQuotaException;
use App\Integrations\Gemini\SpiritGeminiAI;
use App\Integrations\Gemini\WineGeminiAI;
use App\Jobs\Analysis\AnalyseDrinkJob;
use App\Models\Beer\BeerBeer;
use App\Models\Cellar\CellarWine;
use App\Models\Spirit\SpiritSpirit;
use App\Models\User;
use App\Services\Push\PushService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DrinkAnalysisService
{
    public const STATUS_NONE = 'none';

    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETE = 'complete';

    public const STATUS_FAILED = 'failed';

    /** Named Cloudinary transform Gemini reads labels from (config/media.php). */
    public const ANALYSIS_TRANSFORM = 'nexus_analysis';

    /**
     * A pending analysis older than this is assumed lost (worker died) and may
     * be queued again; younger ones are left to finish rather than duplicated.
     */
    public const PENDING_STALE_MINUTES = 10;

    public function __construct(
        private readonly WineGeminiAI $wineAi,
        private readonly BeerGeminiAI $beerAi,
        private readonly SpiritGeminiAI $spiritAi,
        private readonly DrinkAnalysisApplier $applier,
        private readonly PushService $push,
    ) {}

    /**
     * Queue or short-circuit analysis for a domain journal record.
     *
     * @return array{status: string, model: Model}
     */
    public function requestAnalysis(User $user, Model $record, bool $force = false, ?string $extraContext = null): array
    {
        $this->assertOwned($user, $record);

        if (! $force && method_exists($record, 'isAnalysisComplete') && $record->isAnalysisComplete()) {
            return ['status' => self::STATUS_COMPLETE, 'model' => $record->fresh()];
        }

        if ($this->isInFlight($record)) {
            return ['status' => self::STATUS_PENDING, 'model' => $record->fresh()];
        }

        $record->forceFill([
            'analysis_status' => self::STATUS_PENDING,
            'analysis_error' => null,
        ])->save();

        AnalyseDrinkJob::dispatch(
            $this->morphType($record),
            (int) $record->getKey(),
            $force,
            $extraContext,
        )->onQueue((string) config('services.gemini.queue', 'default'));

        return ['status' => self::STATUS_PENDING, 'model' => $record->fresh()];
    }

    public function runAnalysis(string $type, int $id, bool $force = false, ?string $extraContext = null): Model
    {
        $record = $this->resolveRecord($type, $id);

        if (! $force && method_exists($record, 'isAnalysisComplete') && $record->isAnalysisComplete()) {
            return $record;
        }

        $record->forceFill([
            'analysis_status' => self::STATUS_PENDING,
            'analysis_error' => null,
        ])->save();

        $ai = $this->aiFor($type);
        $input = $this->buildInput($record, $type, $extraContext);

        try {
            $analysis = $ai->analyse($input);
            $this->applier->apply($record, $analysis, $type, $input);
            $fresh = $record->fresh() ?? $record;
            $this->push->analysisFinished($fresh, $type);

            return $fresh;
        } catch (GeminiQuotaException $e) {
            $record->forceFill([
                'analysis_status' => self::STATUS_PENDING,
                'analysis_error' => 'Quota temporarily exhausted; will retry.',
            ])->save();
            throw $e;
        } catch (GeminiException $e) {
            $record->forceFill([
                'analysis_status' => self::STATUS_FAILED,
                'analysis_error' => Str::limit($e->getMessage(), 480),
            ])->save();
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('drink.analysis.failed', [
                'type' => $type,
                'id' => $id,
                'message' => $e->getMessage(),
            ]);
            $record->forceFill([
                'analysis_status' => self::STATUS_FAILED,
                'analysis_error' => 'Analysis failed unexpectedly.',
            ])->save();
            throw $e;
        }
    }

    public function buildInput(Model $record, string $type, ?string $extraContext = null): AnalysisInput
    {
        $fields = match ($type) {
            'cellar_wine' => [
                'name' => $record->getAttribute('name'),
                'producer' => $record->getAttribute('producer_name'),
                'vintage' => $record->getAttribute('vintage'),
                'wine_type' => $record->getAttribute('wine_type'),
                'region' => $record->getAttribute('region_name'),
                'country' => $record->getAttribute('country'),
                'notes' => $record->getAttribute('notes'),
            ],
            'beer_beer' => [
                'name' => $record->getAttribute('name'),
                'producer' => $record->relationLoaded('brewery')
                    ? $record->getRelation('brewery')?->name
                    : $record->brewery?->name,
                'style' => $record->relationLoaded('style')
                    ? $record->getRelation('style')?->name
                    : $record->style?->name,
                'abv' => $record->getAttribute('abv'),
                'ibu' => $record->getAttribute('ibu'),
                'format' => $record->getAttribute('format'),
                'notes' => $record->getAttribute('notes'),
            ],
            'spirit_spirit' => [
                'name' => $record->getAttribute('name'),
                'producer' => $record->getAttribute('producer'),
                'category' => $record->getAttribute('category'),
                'age_statement' => $record->getAttribute('age_statement'),
                'abv' => $record->getAttribute('abv'),
                'region' => $record->getAttribute('region'),
                'country' => $record->getAttribute('country'),
                'notes' => $record->getAttribute('notes'),
            ],
            default => [],
        };

        $imageUrl = $this->resolveCoverImageUrl($record);

        return new AnalysisInput(
            fields: $fields,
            extraContext: $extraContext,
            imageUrl: $imageUrl,
            imageMimeType: $imageUrl === null ? null : $this->analysisImageMime($imageUrl),
        );
    }

    /**
     * Public image URL for Gemini remote fetch: the uncropped ~1k analysis
     * transform rather than the 2k master or the 3:2 card crop (which cut
     * bottle labels and made small print like ABV unreadable).
     */
    private function resolveCoverImageUrl(Model $record): ?string
    {
        $url = null;
        if (method_exists($record, 'resolvedImageUrl')) {
            $url = $record->resolvedImageUrl();
        }
        if (! is_string($url) || $url === '') {
            return null;
        }

        return $this->analysisImageUrl($url);
    }

    public function analysisImageUrl(string $url): string
    {
        if (! str_contains($url, 'res.cloudinary.com') || ! str_contains($url, '/image/upload/')) {
            return $url;
        }

        $rewritten = preg_replace(
            '#(/image/upload/)(?:t_[^/]+/)?#',
            '$1t_'.self::ANALYSIS_TRANSFORM.'/',
            $url,
            1,
        );

        return is_string($rewritten) && $rewritten !== '' ? $rewritten : $url;
    }

    /**
     * The analysis transform always delivers JPEG; other URLs keep the caller's
     * best guess.
     */
    public function analysisImageMime(string $analysisUrl, string $fallback = 'image/jpeg'): string
    {
        return str_contains($analysisUrl, '/t_'.self::ANALYSIS_TRANSFORM.'/') ? 'image/jpeg' : $fallback;
    }

    private function isInFlight(Model $record): bool
    {
        if ($record->getAttribute('analysis_status') !== self::STATUS_PENDING) {
            return false;
        }

        $since = $record->getAttribute('updated_at');

        return $since instanceof \DateTimeInterface
            && $since > now()->subMinutes(self::PENDING_STALE_MINUTES);
    }

    private function aiFor(string $type): BaseGeminiAI
    {
        return match ($type) {
            'cellar_wine' => $this->wineAi,
            'beer_beer' => $this->beerAi,
            'spirit_spirit' => $this->spiritAi,
            default => throw new \InvalidArgumentException("Unsupported analysis type [{$type}]."),
        };
    }

    public function morphType(Model $record): string
    {
        return match (true) {
            $record instanceof CellarWine => 'cellar_wine',
            $record instanceof BeerBeer => 'beer_beer',
            $record instanceof SpiritSpirit => 'spirit_spirit',
            default => throw new \InvalidArgumentException('Unsupported analysis model.'),
        };
    }

    public function resolveRecord(string $type, int $id): Model
    {
        $model = match ($type) {
            'cellar_wine' => CellarWine::query()->find($id),
            'beer_beer' => BeerBeer::query()->with(['brewery', 'style'])->find($id),
            'spirit_spirit' => SpiritSpirit::query()->find($id),
            default => null,
        };

        if ($model === null) {
            throw new \RuntimeException("Record {$type}#{$id} not found for analysis.");
        }

        return $model;
    }

    private function assertOwned(User $user, Model $record): void
    {
        if ((int) $record->getAttribute('user_id') !== (int) $user->id) {
            abort(404);
        }
    }
}
