<?php

namespace App\Services\Photography;

use App\Models\Photography\Photo;
use App\Models\Photography\PhotoAchievement;
use App\Models\Photography\PhotoChallenge;
use App\Models\Photography\PhotoCollection;
use App\Models\Photography\PhotoPreset;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Evaluates all 60 photography achievements, persists newly unlocked records
 * so earned badges stay permanently unlocked even if photos are later deleted,
 * and returns badge icon keys for web & mobile rendering.
 */
class PhotoAchievementService
{
    /**
     * @param  Collection<int, Photo>|null  $preloadedPhotos
     * @return array{achievements: array<int, array<string, mixed>>, unlocked_count: int, total_count: int}
     */
    public function forUser(User $user, ?Collection $preloadedPhotos = null): array
    {
        $photos = $preloadedPhotos ?? Photo::query()
            ->where('user_id', $user->id)
            ->get([
                'id',
                'parent_photo_id',
                'title',
                'caption',
                'focal_length',
                'aperture',
                'iso',
                'edit_params',
                'ai_feedback',
                'is_featured',
            ]);

        $totalPhotos = $photos->count();
        $featuredCount = $photos->where('is_featured', true)->count();
        $editedCount = $photos->filter(fn (Photo $p) => $this->hasCustomEdits($p->edit_params))->count();
        $titledCount = $photos->filter(fn (Photo $p) => trim((string) $p->title) !== '' && trim((string) $p->caption) !== '')->count();

        $collectionsCount = PhotoCollection::query()->where('user_id', $user->id)->count();
        $presetsCount = PhotoPreset::query()->where('user_id', $user->id)->count();
        $multiTaggedCount = DB::table('photo_collection_photo')
            ->join('photos', 'photos.id', '=', 'photo_collection_photo.photo_id')
            ->where('photos.user_id', $user->id)
            ->select('photo_collection_photo.photo_id')
            ->groupBy('photo_collection_photo.photo_id')
            ->havingRaw('COUNT(*) >= 2')
            ->get()
            ->count();

        $completedChallenges = PhotoChallenge::query()
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->count();

        $scoresById = [];
        $analyzedCount = 0;
        $score6 = 0;
        $score7 = 0;
        $score8 = 0;
        $score9 = 0;
        $score10 = 0;
        $comp8 = 0;
        $light8 = 0;
        $color8 = 0;

        $wideOpen = 0;
        $ultraWideOpen = 0;
        $stoppedDown = 0;
        $deepFocus = 0;
        $lowIso = 0;
        $baseIso = 0;
        $highIso = 0;
        $extremeIso = 0;
        $focals = [];

        foreach ($photos as $p) {
            $fb = is_array($p->ai_feedback) ? $p->ai_feedback : null;
            if ($fb !== null && isset($fb['score']) && is_numeric($fb['score'])) {
                $s = (int) $fb['score'];
                $scoresById[$p->id] = $s;
                $analyzedCount++;
                if ($s >= 6) {
                    $score6++;
                }
                if ($s >= 7) {
                    $score7++;
                }
                if ($s >= 8) {
                    $score8++;
                }
                if ($s >= 9) {
                    $score9++;
                }
                if ($s >= 10) {
                    $score10++;
                }

                $skills = is_array($fb['skill_scores'] ?? null) ? $fb['skill_scores'] : [];
                if (($skills['composition'] ?? 0) >= 8) {
                    $comp8++;
                }
                if (($skills['lighting'] ?? 0) >= 8) {
                    $light8++;
                }
                if (($skills['color'] ?? 0) >= 8) {
                    $color8++;
                }
            }

            $ap = $this->parseAperture($p->aperture);
            if ($ap !== null) {
                if ($ap <= 2.8) {
                    $wideOpen++;
                }
                if ($ap <= 1.8) {
                    $ultraWideOpen++;
                }
                if ($ap >= 8.0) {
                    $stoppedDown++;
                }
                if ($ap >= 11.0) {
                    $deepFocus++;
                }
            }

            if ($p->iso !== null) {
                if ($p->iso <= 200) {
                    $lowIso++;
                }
                if ($p->iso <= 100) {
                    $baseIso++;
                }
                if ($p->iso >= 1600) {
                    $highIso++;
                }
                if ($p->iso >= 3200) {
                    $extremeIso++;
                }
            }

            if ($p->focal_length !== null && trim($p->focal_length) !== '') {
                $focals[trim($p->focal_length)] = true;
            }
        }

        $focalCount = count($focals);
        $avgScore = $analyzedCount > 0 ? array_sum($scoresById) / $analyzedCount : 0.0;

        $retriesCount = $photos->whereNotNull('parent_photo_id')->count();
        $bestJump = 0;
        foreach ($photos->whereNotNull('parent_photo_id') as $retry) {
            $parentScore = $scoresById[$retry->parent_photo_id] ?? null;
            $retryScore = $scoresById[$retry->id] ?? null;
            if ($parentScore !== null && $retryScore !== null) {
                $bestJump = max($bestJump, $retryScore - $parentScore);
            }
        }

        // Load previously unlocked badges so they remain permanently unlocked.
        $existing = PhotoAchievement::query()
            ->where('user_id', $user->id)
            ->pluck('unlocked_at', 'achievement_key');

        $rawItems = [
            // Volume & Archive (8)
            ['first_frame', 'Volume', 'First Frame', 'Upload 1 photo', 1, $totalPhotos, 'bronze', 'camera'],
            ['starter_roll', 'Volume', 'First Five', 'Upload 5 photos', 5, $totalPhotos, 'bronze', 'image'],
            ['contact_sheet', 'Volume', 'Contact Sheet', 'Upload 10 photos', 10, $totalPhotos, 'bronze', 'grid'],
            ['roll_24', 'Volume', 'Roll of 24', 'Upload 24 photos', 24, $totalPhotos, 'silver', 'film'],
            ['roll_of_film', 'Volume', 'Roll of 36', 'Upload 36 photos', 36, $totalPhotos, 'silver', 'aperture'],
            ['archive_50', 'Volume', 'Building the Archive', 'Upload 50 photos', 50, $totalPhotos, 'gold', 'layers'],
            ['century_club', 'Volume', 'Century Club', 'Upload 100 photos', 100, $totalPhotos, 'gold', 'crown'],
            ['vault_250', 'Volume', 'Life Behind the Lens', 'Upload 250 photos', 250, $totalPhotos, 'platinum', 'gem'],

            // Collections & Organization (8)
            ['first_collection', 'Collections', 'Curator', 'Create 1 collection', 1, $collectionsCount, 'bronze', 'folder'],
            ['curator_3', 'Collections', 'Exhibitionist', 'Create 3 collections', 3, $collectionsCount, 'silver', 'folders'],
            ['curator_5', 'Collections', 'Gallery Director', 'Create 5 collections', 5, $collectionsCount, 'gold', 'library'],
            ['curator_10', 'Collections', 'Museum Archive', 'Create 10 collections', 10, $collectionsCount, 'platinum', 'landmark'],
            ['multi_tag', 'Collections', 'Cross-Referenced', 'Put 1 photo in 2+ collections', 1, $multiTaggedCount, 'bronze', 'tag'],
            ['multi_tag_5', 'Collections', 'Well Organized', 'Put 5 photos in 2+ collections', 5, $multiTaggedCount, 'silver', 'tags'],
            ['featured_1', 'Collections', 'Hero Shot', 'Feature 1 photo', 1, $featuredCount, 'bronze', 'star'],
            ['featured_10', 'Collections', 'Gallery Wall', 'Feature 10 photos', 10, $featuredCount, 'gold', 'sparkles'],

            // Darkroom & Editing (8)
            ['first_edit', 'Darkroom', 'Into the Darkroom', 'Save custom edits on 1 photo', 1, $editedCount, 'bronze', 'sliders'],
            ['edits_10', 'Darkroom', 'Tone Sculptor', 'Save custom edits on 10 photos', 10, $editedCount, 'silver', 'contrast'],
            ['edits_25', 'Darkroom', 'Master Printer', 'Save custom edits on 25 photos', 25, $editedCount, 'gold', 'palette'],
            ['first_preset', 'Darkroom', 'Recipe Maker', 'Save 1 edit preset', 1, $presetsCount, 'bronze', 'bookmark'],
            ['preset_3', 'Darkroom', 'Colorist', 'Save 3 edit presets', 3, $presetsCount, 'silver', 'wand'],
            ['preset_5', 'Darkroom', 'Signature Look', 'Save 5 edit presets', 5, $presetsCount, 'gold', 'flask'],
            ['preset_10', 'Darkroom', 'Film Stock Library', 'Save 10 edit presets', 10, $presetsCount, 'platinum', 'swatch'],
            ['titled_10', 'Darkroom', 'Storyteller', 'Add titles & captions to 10 photos', 10, $titledCount, 'silver', 'pen'],

            // AI Coach & Critiques (9)
            ['first_critique', 'AI Coach', 'Open to Feedback', 'Analyze 1 photo', 1, $analyzedCount, 'bronze', 'message'],
            ['critique_5', 'AI Coach', 'Second Opinion', 'Analyze 5 photos', 5, $analyzedCount, 'bronze', 'eye'],
            ['critique_10', 'AI Coach', 'Dedicated Student', 'Analyze 10 photos', 10, $analyzedCount, 'silver', 'graduation'],
            ['critique_25', 'AI Coach', 'Eye for Craft', 'Analyze 25 photos', 25, $analyzedCount, 'gold', 'scan'],
            ['critique_50', 'AI Coach', 'Critique Veteran', 'Analyze 50 photos', 50, $analyzedCount, 'gold', 'brain'],
            ['critique_100', 'AI Coach', 'Relentless Learner', 'Analyze 100 photos', 100, $analyzedCount, 'platinum', 'infinity'],
            ['comp_8', 'AI Coach', 'Framing Eye', 'Composition 8+ on 3 photos', 3, $comp8, 'silver', 'frame'],
            ['light_8', 'AI Coach', 'Light Chaser', 'Lighting 8+ on 3 photos', 3, $light8, 'silver', 'sun'],
            ['color_8', 'AI Coach', 'Color Harmony', 'Color 8+ on 3 photos', 3, $color8, 'silver', 'rainbow'],

            // Score & Mastery (9)
            ['score_6', 'Score', 'Getting Warm', 'Score 6+ on a photo', 1, $score6, 'bronze', 'flame'],
            ['score_7', 'Score', 'Solid Frame', 'Score 7+ on a photo', 1, $score7, 'bronze', 'check'],
            ['score_8', 'Score', 'Sharp Eye', 'Score 8+ on a photo', 1, $score8, 'silver', 'target'],
            ['score_8_5x', 'Score', 'High Standard', 'Score 8+ on 5 photos', 5, $score8, 'gold', 'award'],
            ['score_9', 'Score', 'Wall Worthy', 'Score 9+ on a photo', 1, $score9, 'gold', 'medal'],
            ['score_9_3x', 'Score', 'Gallery Grade', 'Score 9+ on 3 photos', 3, $score9, 'platinum', 'trophy'],
            ['score_10', 'Score', 'Masterpiece', 'Score 10/10 on a photo', 1, $score10, 'platinum', 'diamond'],
            ['avg_70', 'Score', 'Finding Your Groove', 'Avg score ≥ 7.0 (min 5 analyzed)', 1, ($analyzedCount >= 5 && $avgScore >= 7.0) ? 1 : 0, 'silver', 'trending'],
            ['avg_75', 'Score', 'Consistent Craft', 'Avg score ≥ 7.5 (min 10 analyzed)', 1, ($analyzedCount >= 10 && $avgScore >= 7.5) ? 1 : 0, 'gold', 'shield'],

            // Craft, Exposure & Gear (10)
            ['wide_open', 'Craft', 'Bokeh Chaser', 'Shoot at f/2.8 or wider', 1, $wideOpen, 'bronze', 'circle'],
            ['ultra_wide_open', 'Craft', 'Razor Thin', 'Shoot at f/1.8 or wider', 1, $ultraWideOpen, 'silver', 'focus'],
            ['stopped_down', 'Craft', 'Sharp Edge to Edge', 'Shoot at f/8 or narrower', 1, $stoppedDown, 'bronze', 'maximize'],
            ['deep_focus', 'Craft', 'Landscape Lock', 'Shoot at f/11 or narrower', 1, $deepFocus, 'silver', 'mountain'],
            ['low_iso', 'Craft', 'Clean Signal', 'Shoot at ISO 200 or below', 1, $lowIso, 'bronze', 'droplet'],
            ['base_iso', 'Craft', 'Pure Light', 'Shoot at ISO 100 or below', 1, $baseIso, 'silver', 'sunrise'],
            ['high_iso', 'Craft', 'After Dark', 'Shoot at ISO 1600 or above', 1, $highIso, 'silver', 'moon'],
            ['extreme_iso', 'Craft', 'Night Owl', 'Shoot at ISO 3200 or above', 1, $extremeIso, 'gold', 'zap'],
            ['focal_variety', 'Craft', 'Prime Mover', 'Shoot with 3+ focal lengths', 3, $focalCount, 'silver', 'compass'],
            ['focal_master', 'Craft', 'Full Range', 'Shoot with 5+ focal lengths', 5, $focalCount, 'gold', 'telescope'],

            // Challenges & Growth (8)
            ['challenge_1', 'Challenges', 'Mission Accepted', 'Complete 1 Shoot Challenge', 1, $completedChallenges, 'bronze', 'flag'],
            ['challenge_3', 'Challenges', 'Finding Rhythm', 'Complete 3 Shoot Challenges', 3, $completedChallenges, 'silver', 'calendar'],
            ['challenge_5', 'Challenges', 'Weekly Regular', 'Complete 5 Shoot Challenges', 5, $completedChallenges, 'silver', 'repeat'],
            ['challenge_10', 'Challenges', 'Challenge Veteran', 'Complete 10 Shoot Challenges', 10, $completedChallenges, 'gold', 'rocket'],
            ['challenge_25', 'Challenges', 'Unstoppable', 'Complete 25 Shoot Challenges', 25, $completedChallenges, 'platinum', 'bolt'],
            ['first_retry', 'Challenges', 'Second Take', 'Complete 1 Re-shoot Drill retry', 1, $retriesCount, 'bronze', 'refresh'],
            ['retry_5', 'Challenges', 'Deliberate Practice', 'Complete 5 Re-shoot Drill retries', 5, $retriesCount, 'silver', 'activity'],
            ['growth_jump', 'Challenges', 'Level Up', 'Retry scores +2 higher than original', 2, $bestJump, 'gold', 'arrow_up'],
        ];

        $now = now();
        $newRows = [];
        $items = [];

        foreach ($rawItems as [$key, $category, $title, $description, $target, $current, $tier, $icon]) {
            $wasUnlocked = $existing->has($key);
            $nowUnlocked = $current >= $target;
            $unlocked = $wasUnlocked || $nowUnlocked;

            if (! $wasUnlocked && $nowUnlocked) {
                $newRows[] = [
                    'user_id' => $user->id,
                    'achievement_key' => $key,
                    'unlocked_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $unlockedAt = $wasUnlocked
                ? $existing->get($key)?->toIso8601String()
                : ($nowUnlocked ? $now->toIso8601String() : null);

            $items[] = [
                'key' => $key,
                'category' => $category,
                'title' => $title,
                'description' => $description,
                'target' => $target,
                'progress' => $unlocked ? $target : max(0, min($target, $current)),
                'unlocked' => $unlocked,
                'unlocked_at' => $unlockedAt,
                'tier' => $tier,
                'icon' => $icon,
            ];
        }

        if ($newRows !== []) {
            DB::table('photo_achievements')->insertOrIgnore($newRows);
        }

        $unlockedCount = count(array_filter($items, fn (array $a) => $a['unlocked']));

        return [
            'achievements' => $items,
            'unlocked_count' => $unlockedCount,
            'total_count' => count($items),
        ];
    }

    private function hasCustomEdits(?array $params): bool
    {
        if (! is_array($params) || $params === []) {
            return false;
        }
        foreach (['exposure', 'contrast', 'highlights', 'shadows', 'saturation', 'temperature', 'vignette'] as $k) {
            if (($params[$k] ?? 0) !== 0) {
                return true;
            }
        }

        return ($params['aspect'] ?? 'original') !== 'original';
    }

    private function parseAperture(?string $value): ?float
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        if (preg_match('/(\d+(?:\.\d+)?)/', $value, $m) === 1) {
            return (float) $m[1];
        }

        return null;
    }
}
