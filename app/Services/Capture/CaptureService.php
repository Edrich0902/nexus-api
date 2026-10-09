<?php

namespace App\Services\Capture;

use App\Integrations\Gemini\CaptureGeminiAI;
use App\Models\Beer\BeerBrewery;
use App\Models\Beer\BeerStyle;
use App\Models\Media\MediaAsset;
use App\Models\User;
use App\Services\Analysis\DrinkAnalysisService;
use App\Services\Beer\BeerService;
use App\Services\Beer\BreweryService;
use App\Services\Cellar\CellarWineService;
use App\Services\Media\MediaAttachmentService;
use App\Services\Media\MediaService;
use App\Services\Spirit\SpiritService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Mobile "point the camera at it" flow: identify a label photo, then commit
 * the reviewed fields as a collection record with the photo as its cover.
 */
class CaptureService
{
    public const COMMIT_KINDS = ['wine', 'beer', 'spirit'];

    private const ROUTES = [
        'wine' => '/cellar/wines/%d',
        'beer' => '/beer/beers/%d',
        'spirit' => '/spirits/%d',
    ];

    private const MORPH = [
        'wine' => 'cellar_wine',
        'beer' => 'beer_beer',
        'spirit' => 'spirit_spirit',
    ];

    public function __construct(
        private readonly MediaService $media,
        private readonly MediaAttachmentService $attachments,
        private readonly CaptureGeminiAI $ai,
        private readonly DrinkAnalysisService $analysis,
        private readonly CellarWineService $wines,
        private readonly BeerService $beers,
        private readonly BreweryService $breweries,
        private readonly SpiritService $spirits,
    ) {}

    /**
     * @return array{media: MediaAsset, identification: array{kind: string, confidence: float, fields: array<string, mixed>}}
     */
    public function identify(User $user, UploadedFile $file, ?string $hint = null): array
    {
        $asset = $this->media->upload($user, $file, ['collection' => 'capture']);

        $imageUrl = $this->analysis->analysisImageUrl((string) $asset->secure_url);
        $identification = $this->ai->identify(
            $imageUrl,
            $this->analysis->analysisImageMime($imageUrl, $this->mimeFor($asset)),
            $hint,
        );
        unset($identification['model']);

        return ['media' => $asset, 'identification' => $identification];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{kind: string, id: int, route: string, analysis_status: string}
     */
    public function commit(User $user, int $mediaId, string $kind, array $fields, ?float $rating = null): array
    {
        $asset = MediaAsset::query()
            ->whereKey($mediaId)
            ->where('user_id', $user->id)
            ->first();

        if ($asset === null) {
            abort(404);
        }

        $record = DB::transaction(function () use ($user, $asset, $kind, $fields, $rating): Model {
            $record = match ($kind) {
                'wine' => $this->wines->create($user, [
                    'name' => $fields['name'],
                    'producer_name' => $fields['producer_name'] ?? null,
                    'vintage' => $fields['vintage'] ?? null,
                    'wine_type' => $fields['wine_type'] ?? null,
                    'region_name' => $fields['region_name'] ?? null,
                    'country' => $fields['country'] ?? null,
                    'rating' => $rating,
                ]),
                'beer' => $this->beers->create($user, [
                    'name' => $fields['name'],
                    'beer_brewery_id' => $this->breweryId($user, $fields['brewery'] ?? null),
                    'beer_style_id' => $this->styleId($fields['style'] ?? null),
                    'abv' => $fields['abv'] ?? null,
                    'ibu' => $fields['ibu'] ?? null,
                    'format' => $fields['format'] ?? null,
                    'rating' => $rating,
                ]),
                'spirit' => $this->spirits->create($user, [
                    'name' => $fields['name'],
                    'producer' => $fields['producer'] ?? null,
                    'category' => $fields['category'] ?? null,
                    'age_statement' => $fields['age_statement'] ?? null,
                    'abv' => $fields['abv'] ?? null,
                    'region' => $fields['region'] ?? null,
                    'country' => $fields['country'] ?? null,
                    'rating' => $rating,
                ]),
            };

            $this->attachments->attach($user, $asset, self::MORPH[$kind], (int) $record->getKey(), 'cover');

            return $record;
        });

        $result = $this->analysis->requestAnalysis($user, $record->fresh() ?? $record);

        return [
            'kind' => $kind,
            'id' => (int) $record->getKey(),
            'route' => sprintf(self::ROUTES[$kind], $record->getKey()),
            'analysis_status' => $result['status'],
        ];
    }

    private function breweryId(User $user, mixed $name): ?int
    {
        if (! is_string($name) || trim($name) === '') {
            return null;
        }

        $name = trim($name);
        $existing = BeerBrewery::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->value('id');

        return $existing !== null
            ? (int) $existing
            : (int) $this->breweries->createManual($user, ['name' => $name])->id;
    }

    private function styleId(mixed $name): ?int
    {
        if (! is_string($name) || trim($name) === '') {
            return null;
        }

        $id = BeerStyle::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function mimeFor(MediaAsset $asset): string
    {
        return match (strtolower((string) $asset->format)) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'heic', 'heif' => 'image/heic',
            default => 'image/jpeg',
        };
    }
}
