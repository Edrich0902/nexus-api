<?php

namespace App\Http\Controllers\Api\V1\Photography;

use App\Http\Controllers\Controller;
use App\Integrations\Gemini\Exceptions\GeminiException;
use App\Integrations\Gemini\Exceptions\GeminiQuotaException;
use App\Integrations\Gemini\PhotographyGeminiAI;
use App\Models\Photography\Photo;
use App\Models\Photography\PhotoChallenge;
use App\Models\Photography\PhotoCollection;
use App\Models\Photography\PhotoPreset;
use App\Services\Media\MediaService;
use App\Services\Photography\PhotoAchievementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class PhotoController extends Controller
{
    public function __construct(
        private readonly MediaService $media,
        private readonly PhotographyGeminiAI $ai,
        private readonly PhotoAchievementService $achievements,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Photo::query()
            ->where('user_id', $user->id)
            ->with('collections:id,name');

        if ($request->filled('collection_id')) {
            $cid = (int) $request->input('collection_id');
            $query->whereHas('collections', fn ($q) => $q->where('photo_collections.id', $cid));
        }
        if ($request->filled('camera')) {
            $query->where('camera_model', (string) $request->input('camera'));
        }
        if ($request->filled('lens')) {
            $query->where('lens', (string) $request->input('lens'));
        }
        if ($request->filled('aperture')) {
            $query->where('aperture', (string) $request->input('aperture'));
        }
        if ($request->filled('min_score')) {
            $minScore = max(1, min(10, (int) $request->input('min_score')));
            $query->whereNotNull('ai_feedback')
                ->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(ai_feedback, '$.score')) AS UNSIGNED) >= ?", [$minScore]);
        }
        if ($request->boolean('featured')) {
            $query->where('is_featured', true);
        }

        $sort = (string) $request->input('sort', 'newest');
        match ($sort) {
            'oldest' => $query->orderBy('taken_at')->orderBy('id'),
            'taken' => $query->orderByDesc('taken_at')->orderByDesc('id'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };

        $perPage = max(1, min(60, (int) $request->input('per_page', 24)));
        $paginator = $query->paginate($perPage);

        $cameras = Photo::query()
            ->where('user_id', $user->id)
            ->whereNotNull('camera_model')
            ->distinct()
            ->orderBy('camera_model')
            ->pluck('camera_model')
            ->values();

        $lenses = Photo::query()
            ->where('user_id', $user->id)
            ->whereNotNull('lens')
            ->distinct()
            ->orderBy('lens')
            ->pluck('lens')
            ->values();

        $apertures = Photo::query()
            ->where('user_id', $user->id)
            ->whereNotNull('aperture')
            ->distinct()
            ->orderBy('aperture')
            ->pluck('aperture')
            ->values();

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'cameras' => $cameras,
                'lenses' => $lenses,
                'apertures' => $apertures,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'file' => ['required', 'file', 'image', 'max:20480'],
            'title' => ['nullable', 'string', 'max:160'],
            'caption' => ['nullable', 'string', 'max:2000'],
            'is_featured' => ['nullable', 'boolean'],
            'parent_photo_id' => ['nullable', 'integer', Rule::exists('photos', 'id')->where('user_id', $user->id)],
            'collection_ids' => ['nullable', 'array'],
            'collection_ids.*' => ['integer', Rule::exists('photo_collections', 'id')->where('user_id', $user->id)],
        ]);

        /** @var UploadedFile $file */
        $file = $validated['file'];
        $localExif = $this->extractExif($file);

        // Cloudinary is the sole source of truth — nothing saved to server disk.
        // Request image_metadata so EXIF works even when PHP's exif extension isn't enabled in php-fpm.
        $asset = $this->media->upload($user, $file, [
            'collection' => 'photography',
            'alt_text' => $validated['title'] ?? null,
            'image_metadata' => true,
        ]);

        $exif = array_merge($this->extractExifFromCloudinary($asset->source_meta), $localExif);

        $photo = DB::transaction(function () use ($user, $asset, $validated, $exif): Photo {
            $thumbUrl = $this->transformUrl($asset->secure_url, 'nexus_card_hd');

            $photo = Photo::query()->create([
                'user_id' => $user->id,
                'parent_photo_id' => $validated['parent_photo_id'] ?? null,
                'media_asset_id' => $asset->id,
                'cloudinary_public_id' => $asset->public_id,
                'url' => $asset->secure_url,
                'thumb_url' => $thumbUrl,
                'width' => $asset->width,
                'height' => $asset->height,
                'title' => $validated['title'] ?? pathinfo((string) $validated['file']->getClientOriginalName(), PATHINFO_FILENAME),
                'caption' => $validated['caption'] ?? null,
                'taken_at' => $exif['taken_at'] ?? null,
                'camera_make' => $exif['camera_make'] ?? null,
                'camera_model' => $exif['camera_model'] ?? null,
                'lens' => $exif['lens'] ?? null,
                'focal_length' => $exif['focal_length'] ?? null,
                'aperture' => $exif['aperture'] ?? null,
                'shutter_speed' => $exif['shutter_speed'] ?? null,
                'iso' => $exif['iso'] ?? null,
                'is_featured' => (bool) ($validated['is_featured'] ?? false),
            ]);

            if (! empty($validated['collection_ids'])) {
                $photo->collections()->sync($validated['collection_ids']);
            }

            return $photo->load('collections:id,name');
        });

        return response()->json(['data' => $photo], 201);
    }

    public function show(Request $request, Photo $photo): JsonResponse
    {
        abort_if($photo->user_id !== $request->user()->id, 403);

        return response()->json([
            'data' => $photo->load([
                'collections:id,name',
                'parentPhoto:id,title,thumb_url,url,ai_feedback,created_at',
                'retries:id,parent_photo_id,title,thumb_url,url,ai_feedback,created_at',
            ]),
        ]);
    }

    public function update(Request $request, Photo $photo): JsonResponse
    {
        $user = $request->user();
        abort_if($photo->user_id !== $user->id, 403);

        $validated = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:160'],
            'caption' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_featured' => ['sometimes', 'boolean'],
            'edit_params' => ['sometimes', 'nullable', 'array'],
            'edit_params.exposure' => ['sometimes', 'integer', 'between:-50,50'],
            'edit_params.contrast' => ['sometimes', 'integer', 'between:-50,50'],
            'edit_params.highlights' => ['sometimes', 'integer', 'between:-50,50'],
            'edit_params.shadows' => ['sometimes', 'integer', 'between:-50,50'],
            'edit_params.saturation' => ['sometimes', 'integer', 'between:-50,50'],
            'edit_params.temperature' => ['sometimes', 'integer', 'between:-50,50'],
            'edit_params.vignette' => ['sometimes', 'integer', 'between:0,50'],
            'edit_params.aspect' => ['sometimes', Rule::in(['original', '4:5', '1:1', '3:2', '16:9'])],
            'collection_ids' => ['sometimes', 'array'],
            'collection_ids.*' => ['integer', Rule::exists('photo_collections', 'id')->where('user_id', $user->id)],
        ]);

        if (array_key_exists('collection_ids', $validated)) {
            $photo->collections()->sync($validated['collection_ids']);
            unset($validated['collection_ids']);
        }

        $photo->fill($validated)->save();

        return response()->json(['data' => $photo->fresh('collections:id,name')]);
    }

    public function destroy(Request $request, Photo $photo): JsonResponse
    {
        $user = $request->user();
        abort_if($photo->user_id !== $user->id, 403);

        $asset = $photo->mediaAsset;
        $photo->delete();

        if ($asset !== null) {
            try {
                $this->media->delete($user, $asset, true);
            } catch (\Throwable $e) {
                Log::warning('photography.cloudinary_delete_failed', [
                    'photo_id' => $photo->id,
                    'public_id' => $asset->public_id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return response()->json(['deleted' => true]);
    }

    public function analyze(Request $request, Photo $photo): JsonResponse
    {
        abort_if($photo->user_id !== $request->user()->id, 403);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $analysisUrl = $this->transformUrl($photo->url, 'nexus_analysis');
        try {
            $feedback = $this->ai->analyse(
                imageUrl: $analysisUrl,
                exif: $photo->only(['camera_make', 'camera_model', 'lens', 'focal_length', 'aperture', 'shutter_speed', 'iso']),
                userContext: $validated['notes'] ?? $photo->caption,
            );
        } catch (GeminiQuotaException $e) {
            return response()->json(['message' => 'AI quota temporarily exhausted. Try again shortly.'], 429);
        } catch (GeminiException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $photo->forceFill([
            'ai_feedback' => $feedback,
            'ai_analyzed_at' => now(),
        ])->save();

        return response()->json(['data' => $photo->fresh('collections:id,name')]);
    }

    public function collections(Request $request): JsonResponse
    {
        $collections = PhotoCollection::query()
            ->where('user_id', $request->user()->id)
            ->withCount('photos')
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $collections]);
    }

    public function storeCollection(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('photo_collections')->where('user_id', $user->id)],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $collection = PhotoCollection::query()->create([
            'user_id' => $user->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
        ]);

        return response()->json(['data' => $collection->loadCount('photos')], 201);
    }

    public function destroyCollection(Request $request, PhotoCollection $collection): JsonResponse
    {
        abort_if($collection->user_id !== $request->user()->id, 403);
        $collection->delete();

        return response()->json(['deleted' => true]);
    }

    public function presets(Request $request): JsonResponse
    {
        $presets = PhotoPreset::query()
            ->where('user_id', $request->user()->id)
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $presets]);
    }

    public function storePreset(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('photo_presets')->where('user_id', $user->id)],
            'params' => ['required', 'array'],
            'params.exposure' => ['sometimes', 'integer', 'between:-50,50'],
            'params.contrast' => ['sometimes', 'integer', 'between:-50,50'],
            'params.highlights' => ['sometimes', 'integer', 'between:-50,50'],
            'params.shadows' => ['sometimes', 'integer', 'between:-50,50'],
            'params.saturation' => ['sometimes', 'integer', 'between:-50,50'],
            'params.temperature' => ['sometimes', 'integer', 'between:-50,50'],
            'params.vignette' => ['sometimes', 'integer', 'between:0,50'],
            'params.aspect' => ['sometimes', Rule::in(['original', '4:5', '1:1', '3:2', '16:9'])],
        ]);

        $preset = PhotoPreset::query()->create([
            'user_id' => $user->id,
            'name' => $validated['name'],
            'params' => $validated['params'],
        ]);

        return response()->json(['data' => $preset], 201);
    }

    public function destroyPreset(Request $request, PhotoPreset $preset): JsonResponse
    {
        abort_if($preset->user_id !== $request->user()->id, 403);
        $preset->delete();

        return response()->json(['deleted' => true]);
    }

    public function currentChallenge(Request $request): JsonResponse
    {
        $challenge = $this->resolveActiveChallenge($request->user()->id);

        return response()->json(['data' => $challenge]);
    }

    public function challengeHistory(Request $request): JsonResponse
    {
        $items = PhotoChallenge::query()
            ->where('user_id', $request->user()->id)
            ->where('status', '!=', 'active')
            ->with('photo:id,title,thumb_url,url,ai_feedback')
            ->orderByDesc('updated_at')
            ->limit(24)
            ->get();

        return response()->json(['data' => $items]);
    }

    public function generateChallenge(Request $request): JsonResponse
    {
        $user = $request->user();

        // Mark any active challenge as skipped so there is never a backlog.
        PhotoChallenge::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->update(['status' => 'skipped']);

        $recentTitles = PhotoChallenge::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(8)
            ->pluck('title')
            ->all();

        $weakAreas = $this->computeWeakAreas($user->id);

        try {
            $generated = $this->ai->generateChallenge($weakAreas, $recentTitles);
        } catch (GeminiQuotaException) {
            return response()->json(['message' => 'AI quota temporarily exhausted. Try again shortly.'], 429);
        } catch (GeminiException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $now = now();
        $challenge = PhotoChallenge::query()->create([
            'user_id' => $user->id,
            'title' => mb_substr(trim((string) ($generated['title'] ?? 'Weekly Shoot')), 0, 120),
            'prompt' => trim((string) ($generated['prompt'] ?? '')),
            'focus_area' => (string) ($generated['focus_area'] ?? 'general'),
            'target_settings' => is_array($generated['target_settings'] ?? null) ? $generated['target_settings'] : null,
            'status' => 'active',
            'starts_at' => $now,
            'ends_at' => $now->copy()->addDays(7),
        ]);

        return response()->json(['data' => $challenge], 201);
    }

    public function skipChallenge(Request $request, PhotoChallenge $challenge): JsonResponse
    {
        abort_if($challenge->user_id !== $request->user()->id, 403);
        if ($challenge->status === 'active') {
            $challenge->update(['status' => 'skipped']);
        }

        return response()->json(['data' => $challenge->fresh()]);
    }

    public function submitChallenge(Request $request, PhotoChallenge $challenge): JsonResponse
    {
        $user = $request->user();
        abort_if($challenge->user_id !== $user->id, 403);

        if ($challenge->status !== 'active' || $challenge->ends_at->isPast()) {
            if ($challenge->status === 'active' && $challenge->ends_at->isPast()) {
                $challenge->update(['status' => 'expired']);
            }

            return response()->json(['message' => 'This challenge is no longer active.'], 422);
        }

        $validated = $request->validate([
            'photo_id' => ['required', 'integer', Rule::exists('photos', 'id')->where('user_id', $user->id)],
        ]);

        $photo = Photo::query()->where('user_id', $user->id)->findOrFail($validated['photo_id']);
        $analysisUrl = $this->transformUrl($photo->url, 'nexus_analysis');

        try {
            $eval = $this->ai->evaluateChallenge($analysisUrl, $challenge->title, $challenge->prompt);
        } catch (GeminiQuotaException) {
            return response()->json(['message' => 'AI quota temporarily exhausted. Try again shortly.'], 429);
        } catch (GeminiException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $challenge->update([
            'photo_id' => $photo->id,
            'status' => 'completed',
            'goal_met' => $eval['goal_met'],
            'feedback' => $eval['feedback'],
            'completed_at' => now(),
        ]);

        return response()->json(['data' => $challenge->fresh('photo:id,title,thumb_url,url,ai_feedback')]);
    }

    public function stats(Request $request): JsonResponse
    {
        $user = $request->user();
        $allPhotos = Photo::query()
            ->where('user_id', $user->id)
            ->orderBy('created_at')
            ->get([
                'id', 'parent_photo_id', 'title', 'caption', 'thumb_url', 'url',
                'lens', 'focal_length', 'aperture', 'shutter_speed', 'iso',
                'edit_params', 'ai_feedback', 'ai_analyzed_at', 'is_featured', 'created_at',
            ]);

        $total = $allPhotos->count();
        $featured = $allPhotos->where('is_featured', true)->count();
        $analyzedRows = $allPhotos->whereNotNull('ai_feedback');

        $scores = [];
        $themeCounts = [];
        $skillTotals = ['composition' => [], 'lighting' => [], 'color' => [], 'exposure' => [], 'focus' => []];
        $gearBuckets = ['by_lens' => [], 'by_focal_length' => [], 'by_aperture' => [], 'by_iso' => []];
        $earliestSummary = null;
        $bestSummary = null;
        $latestSummary = null;

        foreach ($analyzedRows as $row) {
            $fb = is_array($row->ai_feedback) ? $row->ai_feedback : [];
            if (isset($fb['score']) && is_numeric($fb['score'])) {
                $score = (int) $fb['score'];
                $entry = [
                    'id' => $row->id,
                    'title' => $row->title ?? 'Untitled',
                    'score' => $score,
                    'date' => ($row->ai_analyzed_at ?? $row->created_at)?->toDateString(),
                ];
                $scores[] = $entry;

                $summary = [
                    'id' => $row->id,
                    'title' => $row->title ?? 'Untitled',
                    'thumb_url' => $row->thumb_url,
                    'url' => $row->url,
                    'score' => $score,
                    'date' => $entry['date'],
                ];
                $earliestSummary ??= $summary;
                $latestSummary = $summary;
                if ($bestSummary === null || $score > $bestSummary['score']) {
                    $bestSummary = $summary;
                }

                $skills = is_array($fb['skill_scores'] ?? null) ? $fb['skill_scores'] : [];
                foreach (array_keys($skillTotals) as $sk) {
                    if (isset($skills[$sk]) && is_numeric($skills[$sk])) {
                        $skillTotals[$sk][] = (float) $skills[$sk];
                    }
                }

                if ($row->lens) {
                    $gearBuckets['by_lens'][$row->lens][] = $score;
                }
                if ($row->focal_length) {
                    $gearBuckets['by_focal_length'][$row->focal_length][] = $score;
                }
                if ($row->aperture) {
                    $gearBuckets['by_aperture'][$row->aperture][] = $score;
                }
                if ($row->iso !== null) {
                    $bucket = match (true) {
                        $row->iso <= 200 => 'ISO ≤ 200',
                        $row->iso <= 800 => 'ISO 201–800',
                        $row->iso <= 1600 => 'ISO 801–1600',
                        default => 'ISO 1600+',
                    };
                    $gearBuckets['by_iso'][$bucket][] = $score;
                }
            }
            foreach (($fb['improvements'] ?? []) as $tip) {
                if (! is_string($tip)) {
                    continue;
                }
                $clean = trim($tip);
                if ($clean === '') {
                    continue;
                }
                $themeCounts[$clean] = ($themeCounts[$clean] ?? 0) + 1;
            }
        }

        arsort($themeCounts);
        $topTips = collect(array_slice($themeCounts, 0, 5, true))
            ->map(fn (int $count, string $tip) => ['tip' => $tip, 'count' => $count])
            ->values();

        $avgScore = count($scores) > 0
            ? round(array_sum(array_column($scores, 'score')) / count($scores), 1)
            : null;

        $skillBreakdown = collect($skillTotals)
            ->map(fn (array $vals, string $key) => [
                'key' => $key,
                'label' => ucfirst($key),
                'avg' => count($vals) > 0 ? round(array_sum($vals) / count($vals), 1) : null,
                'count' => count($vals),
            ])
            ->values();

        $gearInsights = [];
        foreach ($gearBuckets as $bucketKey => $groups) {
            $rows = [];
            foreach ($groups as $label => $vals) {
                $rows[] = [
                    'label' => (string) $label,
                    'count' => count($vals),
                    'avg_score' => round(array_sum($vals) / count($vals), 1),
                ];
            }
            usort($rows, fn (array $a, array $b) => $b['avg_score'] <=> $a['avg_score']);
            $gearInsights[$bucketKey] = $rows;
        }

        $activeChallenge = $this->resolveActiveChallenge($user->id);
        $completedChallengesCount = PhotoChallenge::query()
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->count();
        $retryPairsCount = $allPhotos->whereNotNull('parent_photo_id')->count();

        $achievementData = $this->achievements->forUser($user, $allPhotos);

        // Home showcase: prefer featured shots, fall back to most recent photos.
        $recentFirst = $allPhotos->sortByDesc('created_at')->values();
        $featuredSpotlight = $recentFirst->where('is_featured', true)->take(6)->values();
        $spotlight = ($featuredSpotlight->isNotEmpty() ? $featuredSpotlight : $recentFirst->take(6)->values())
            ->map(fn (Photo $p) => $p->only(['id', 'title', 'thumb_url', 'url', 'aperture', 'shutter_speed', 'iso', 'focal_length', 'ai_feedback', 'is_featured']));

        return response()->json([
            'data' => [
                'total' => $total,
                'featured' => $featured,
                'analyzed' => count($scores),
                'avg_score' => $avgScore,
                'score_history' => array_slice($scores, -12),
                'top_improvements' => $topTips,
                'skill_breakdown' => $skillBreakdown,
                'gear_insights' => $gearInsights,
                'growth_compare' => [
                    'earliest' => $earliestSummary,
                    'best' => $bestSummary,
                    'latest' => $latestSummary,
                    'delta' => ($earliestSummary && $bestSummary && $earliestSummary['id'] !== $bestSummary['id'])
                        ? $bestSummary['score'] - $earliestSummary['score']
                        : null,
                ],
                'active_challenge' => $activeChallenge,
                'completed_challenges_count' => $completedChallengesCount,
                'retry_pairs_count' => $retryPairsCount,
                'achievements' => $achievementData['achievements'],
                'unlocked_count' => $achievementData['unlocked_count'],
                'total_count' => $achievementData['total_count'],
                'spotlight' => $spotlight,
            ],
        ]);
    }

    private function resolveActiveChallenge(int $userId): ?PhotoChallenge
    {
        $active = PhotoChallenge::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->first();

        if ($active !== null && $active->ends_at->isPast()) {
            $active->update(['status' => 'expired']);

            return null;
        }

        return $active;
    }

    /**
     * @return array<int, string>
     */
    private function computeWeakAreas(int $userId): array
    {
        $rows = Photo::query()
            ->where('user_id', $userId)
            ->whereNotNull('ai_feedback')
            ->latest()
            ->limit(15)
            ->pluck('ai_feedback');

        $totals = ['composition' => [], 'lighting' => [], 'color' => [], 'exposure' => [], 'focus' => []];
        foreach ($rows as $fb) {
            if (! is_array($fb)) {
                continue;
            }
            $skills = is_array($fb['skill_scores'] ?? null) ? $fb['skill_scores'] : [];
            foreach (array_keys($totals) as $k) {
                if (isset($skills[$k]) && is_numeric($skills[$k])) {
                    $totals[$k][] = (float) $skills[$k];
                }
            }
        }

        $avgs = [];
        foreach ($totals as $k => $vals) {
            if (count($vals) > 0) {
                $avgs[$k] = array_sum($vals) / count($vals);
            }
        }
        asort($avgs);

        return array_slice(array_keys($avgs), 0, 2);
    }

    /**
     * Map Cloudinary's returned `image_metadata` dictionary into normalized EXIF fields.
     *
     * @param  array<string, mixed>|null  $meta
     * @return array<string, mixed>
     */
    private function extractExifFromCloudinary(?array $meta): array
    {
        if (! is_array($meta) || $meta === []) {
            return [];
        }

        $focal = $this->formatRatio($meta['FocalLength'] ?? null, 'mm', 0);
        $aperture = $this->formatRatio($meta['FNumber'] ?? ($meta['Aperture'] ?? null), '', 1);
        $shutter = isset($meta['ExposureTime']) ? trim((string) $meta['ExposureTime']) : null;
        if ($shutter !== null && $shutter !== '' && ! str_ends_with($shutter, 's')) {
            $shutter .= 's';
        }
        $isoRaw = $meta['ISO'] ?? ($meta['ISOSpeedRatings'] ?? null);
        $takenAt = null;
        $dateRaw = $meta['DateTimeOriginal'] ?? ($meta['CreateDate'] ?? ($meta['DateTime'] ?? null));
        if (is_string($dateRaw) && trim($dateRaw) !== '') {
            try {
                $takenAt = Carbon::createFromFormat('Y:m:d H:i:s', substr(trim($dateRaw), 0, 19));
            } catch (\Throwable) {
                $takenAt = null;
            }
        }

        return array_filter([
            'camera_make' => isset($meta['Make']) ? trim((string) $meta['Make']) : null,
            'camera_model' => isset($meta['Model']) ? trim((string) $meta['Model']) : null,
            'lens' => isset($meta['LensModel']) ? trim((string) $meta['LensModel']) : (isset($meta['Lens']) ? trim((string) $meta['Lens']) : null),
            'focal_length' => $focal,
            'aperture' => $aperture !== null ? "f/{$aperture}" : null,
            'shutter_speed' => $shutter,
            'iso' => $isoRaw !== null && is_numeric($isoRaw) ? (int) $isoRaw : null,
            'taken_at' => $takenAt,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Best-effort EXIF extraction directly from the uploaded temp file before Cloudinary upload.
     *
     * @return array<string, mixed>
     */
    private function extractExif(UploadedFile $file): array
    {
        if (! function_exists('exif_read_data')) {
            return [];
        }

        $raw = @exif_read_data($file->getRealPath(), 'ANY_TAG', true);
        if (! is_array($raw)) {
            return [];
        }

        $ifd0 = $raw['IFD0'] ?? [];
        $exif = $raw['EXIF'] ?? [];

        $focal = $this->formatRatio($exif['FocalLength'] ?? null, 'mm', 0);
        $aperture = $this->formatRatio($exif['FNumber'] ?? null, '', 1);
        $takenAt = null;
        $dateRaw = $exif['DateTimeOriginal'] ?? ($ifd0['DateTime'] ?? null);
        if (is_string($dateRaw) && trim($dateRaw) !== '') {
            try {
                $takenAt = Carbon::createFromFormat('Y:m:d H:i:s', trim($dateRaw));
            } catch (\Throwable) {
                $takenAt = null;
            }
        }

        return array_filter([
            'camera_make' => isset($ifd0['Make']) ? trim((string) $ifd0['Make']) : null,
            'camera_model' => isset($ifd0['Model']) ? trim((string) $ifd0['Model']) : null,
            'lens' => isset($exif['UndefinedTag:0xA434']) ? trim((string) $exif['UndefinedTag:0xA434']) : null,
            'focal_length' => $focal,
            'aperture' => $aperture !== null ? "f/{$aperture}" : null,
            'shutter_speed' => isset($exif['ExposureTime']) ? trim((string) $exif['ExposureTime']).'s' : null,
            'iso' => isset($exif['ISOSpeedRatings'])
                ? (int) (is_array($exif['ISOSpeedRatings']) ? reset($exif['ISOSpeedRatings']) : $exif['ISOSpeedRatings'])
                : null,
            'taken_at' => $takenAt,
        ], fn ($v) => $v !== null && $v !== '');
    }

    private function formatRatio(mixed $value, string $suffix, int $decimals): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }
        $str = (string) $value;
        if (str_contains($str, '/')) {
            [$num, $den] = array_pad(explode('/', $str, 2), 2, 1);
            $denF = (float) $den;
            if ($denF <= 0) {
                return null;
            }
            $n = ((float) $num) / $denF;
        } else {
            $n = (float) $str;
        }
        if ($n <= 0) {
            return null;
        }

        return number_format($n, $decimals).$suffix;
    }

    private function transformUrl(string $url, string $namedTransform): string
    {
        if (! str_contains($url, 'res.cloudinary.com') || ! str_contains($url, '/image/upload/')) {
            return $url;
        }

        return (string) preg_replace(
            '#/image/upload/(?:t_[^/]+/)?#',
            "/image/upload/t_{$namedTransform}/",
            $url,
            1,
        );
    }
}
