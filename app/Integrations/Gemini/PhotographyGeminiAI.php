<?php

namespace App\Integrations\Gemini;

use App\Integrations\Gemini\Exceptions\GeminiException;

/**
 * Vision-based photography critique & edit coach using the shared GeminiModelRouter.
 */
class PhotographyGeminiAI
{
    public function __construct(
        private readonly GeminiModelRouter $router,
    ) {}

    /**
     * @param  array<string, mixed>  $exif
     * @return array<string, mixed>
     */
    public function analyse(string $imageUrl, array $exif = [], ?string $userContext = null): array
    {
        $exifLines = [];
        foreach (['camera_make', 'camera_model', 'lens', 'focal_length', 'aperture', 'shutter_speed', 'iso'] as $key) {
            if (! empty($exif[$key])) {
                $exifLines[] = "{$key}: {$exif[$key]}";
            }
        }

        $prompt = "Critique this photograph as a strict, fair competition judge (similar to GuruShots, 500px, or Flickr Explore curators) mentoring a hobbyist who genuinely wants to improve.\n";
        if ($exifLines !== []) {
            $prompt .= "Current EXIF metadata:\n- ".implode("\n- ", $exifLines)."\n";
        }
        if ($userContext !== null && trim($userContext) !== '') {
            $prompt .= "Photographer notes: ".trim($userContext)."\n";
        }
        $prompt .= 'Be direct, honest, and constructive: clearly call out technical or compositional flaws and explain exactly how to fix them, while genuinely praising what works well. Do NOT inflate scores out of politeness. Give concrete numeric camera settings (aperture, shutter speed, ISO, focal length, shooting mode, white balance, metering) they should use to reshoot this exact scene better. Return ONLY JSON matching the schema.';

        $system = <<<'PROMPT'
You are a tough, fair photography competition judge and mentor (GuruShots / 500px / editorial jury standard) training a hobbyist photographer. Your job is to accelerate real improvement — never hand out participation scores.

SCORING RUBRIC (apply strictly to BOTH `score` AND every `skill_scores` dimension):
- 1–2: Unusable / severe technical failure (heavily blurred, completely misexposed, unreadable subject).
- 3–4: Casual snapshot with major flaws (cluttered background, flat/harsh light, awkward crop, missed focus, crooked horizon, weak subject separation).
- 5: Average competent snapshot — technically acceptable but ordinary, lacking strong intent, light, or storytelling. This is the baseline for everyday photos.
- 6: Above average — one or two clear strengths, minor preventable flaws holding it back.
- 7: Strong enthusiast shot — intentional composition, good light, clean execution, minor polish needed.
- 8: Competition-ready / GuruShots top-tier — compelling subject, controlled light, deliberate framing, crisp focus, cohesive color.
- 9: Exceptional / award-caliber — memorable light, timing, emotion, and near-flawless execution.
- 10: Rare gallery masterpiece — virtually impossible to improve.

Rules:
- Ground every critique strictly in what is actually visible in the frame and the provided EXIF settings.
- Be blunt about what is wrong (e.g. "distracting white fence behind subject's head", "missed focus on the eyes", "highlights clipped on the sky", "subject centered with dead space"), followed immediately by the concrete fix.
- Also explicitly praise what was genuinely done well (specific, never generic filler).
- `score` should reflect the true overall quality — NOT simply rounded up from the best dimension. Weak critical areas (like missed focus or blown highlights) pull the overall score down.
- In `recommended_settings`, provide concrete target values for this specific scene (e.g. aperture: "f/2.8", shutter_speed: "1/250s", iso: "ISO 100", focal_length: "50mm", mode: "Aperture Priority (A/Av)", white_balance: "Daylight (5500K)", metering: "Spot / Center-Weighted", why: short 1-sentence reason comparing to the current shot).
- In `skill_scores`, rate each craft dimension strictly using the same 1–10 rubric: composition, lighting, color, exposure, focus.
- In `reshoot_drill`, provide one concrete 5-minute practice exercise tailored to fixing the single biggest flaw in this exact frame so the photographer can reshoot and compare.
Suggested edit values MUST use these exact ranges:
- exposure: integer -50 to 50 (0 = neutral)
- contrast: integer -50 to 50 (0 = neutral)
- highlights: integer -50 to 50 (0 = neutral)
- shadows: integer -50 to 50 (0 = neutral)
- saturation: integer -50 to 50 (0 = neutral)
- temperature: integer -50 to 50 (negative = cooler, positive = warmer, 0 = neutral)
- vignette: integer 0 to 50 (0 = none)
PROMPT;

        $schema = [
            'type' => 'object',
            'required' => ['score', 'summary', 'strengths', 'improvements', 'composition', 'lighting', 'color', 'settings_advice', 'recommended_settings', 'skill_scores', 'reshoot_drill', 'suggested_edits'],
            'properties' => [
                'score' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                'summary' => ['type' => 'string'],
                'strengths' => ['type' => 'array', 'items' => ['type' => 'string']],
                'improvements' => ['type' => 'array', 'items' => ['type' => 'string']],
                'composition' => ['type' => 'string'],
                'lighting' => ['type' => 'string'],
                'color' => ['type' => 'string'],
                'settings_advice' => ['type' => 'string'],
                'recommended_settings' => [
                    'type' => 'object',
                    'required' => ['aperture', 'shutter_speed', 'iso', 'focal_length', 'mode', 'white_balance', 'metering', 'why'],
                    'properties' => [
                        'aperture' => ['type' => 'string'],
                        'shutter_speed' => ['type' => 'string'],
                        'iso' => ['type' => 'string'],
                        'focal_length' => ['type' => 'string'],
                        'mode' => ['type' => 'string'],
                        'white_balance' => ['type' => 'string'],
                        'metering' => ['type' => 'string'],
                        'why' => ['type' => 'string'],
                    ],
                ],
                'skill_scores' => [
                    'type' => 'object',
                    'required' => ['composition', 'lighting', 'color', 'exposure', 'focus'],
                    'properties' => [
                        'composition' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                        'lighting' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                        'color' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                        'exposure' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                        'focus' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                    ],
                ],
                'reshoot_drill' => [
                    'type' => 'object',
                    'required' => ['title', 'instructions', 'target_setting', 'goal'],
                    'properties' => [
                        'title' => ['type' => 'string'],
                        'instructions' => ['type' => 'string'],
                        'target_setting' => ['type' => 'string'],
                        'goal' => ['type' => 'string'],
                    ],
                ],
                'suggested_edits' => [
                    'type' => 'object',
                    'required' => ['exposure', 'contrast', 'highlights', 'shadows', 'saturation', 'temperature', 'vignette'],
                    'properties' => [
                        'exposure' => ['type' => 'integer'],
                        'contrast' => ['type' => 'integer'],
                        'highlights' => ['type' => 'integer'],
                        'shadows' => ['type' => 'integer'],
                        'saturation' => ['type' => 'integer'],
                        'temperature' => ['type' => 'integer'],
                        'vignette' => ['type' => 'integer'],
                    ],
                ],
            ],
        ];

        $result = $this->router->generateJson(
            input: [
                ['type' => 'text', 'text' => $prompt],
                [
                    'type' => 'image',
                    'uri' => $imageUrl,
                    'mime_type' => 'image/jpeg',
                ],
            ],
            systemInstruction: $system,
            requiresVision: true,
            responseSchema: $schema,
        );

        $text = trim($result->text);
        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```(?:json)?\s*/i', '', $text) ?? $text;
            $text = preg_replace('/\s*```$/', '', $text) ?? $text;
            $text = trim($text);
        }

        $decoded = json_decode($text, true);
        if (! is_array($decoded)) {
            throw new GeminiException('Model returned non-JSON photography critique.', 422);
        }

        $decoded['model_id'] = $result->modelId;

        return $decoded;
    }

    /**
     * Generate 1 focused weekly shoot challenge tailored to the photographer's weakest areas.
     *
     * @param  array<int, string>  $weakAreas
     * @param  array<int, string>  $recentTitles
     * @return array<string, mixed>
     */
    public function generateChallenge(array $weakAreas = [], array $recentTitles = []): array
    {
        $prompt = "Design ONE creative, practical weekly photography challenge for a hobbyist photographer.\n";
        if ($weakAreas !== []) {
            $prompt .= 'Focus on improving these areas: '.implode(', ', $weakAreas).".\n";
        }
        if ($recentTitles !== []) {
            $prompt .= 'Do NOT repeat any of these recent challenges: '.implode('; ', $recentTitles).".\n";
        }
        $prompt .= 'Keep the title punchy (2-5 words) and the prompt clear enough to shoot in a single outing around home or town. Return ONLY JSON matching the schema.';

        $schema = [
            'type' => 'object',
            'required' => ['title', 'prompt', 'focus_area', 'target_settings'],
            'properties' => [
                'title' => ['type' => 'string'],
                'prompt' => ['type' => 'string'],
                'focus_area' => ['type' => 'string', 'enum' => ['composition', 'lighting', 'color', 'exposure', 'focus', 'general']],
                'target_settings' => [
                    'type' => 'object',
                    'required' => ['aperture', 'shutter_speed', 'iso'],
                    'properties' => [
                        'aperture' => ['type' => 'string'],
                        'shutter_speed' => ['type' => 'string'],
                        'iso' => ['type' => 'string'],
                    ],
                ],
            ],
        ];

        $result = $this->router->generateJson(
            input: [['type' => 'text', 'text' => $prompt]],
            systemInstruction: 'You are a supportive photography mentor creating inspiring weekly shooting missions.',
            requiresVision: false,
            responseSchema: $schema,
        );

        return $this->decodeJson($result->text, 'Model returned non-JSON shoot challenge.');
    }

    /**
     * Evaluate a submitted photo against a shoot challenge prompt.
     *
     * @return array{goal_met: bool, feedback: string}
     */
    public function evaluateChallenge(string $imageUrl, string $title, string $prompt): array
    {
        $text = "Shoot challenge: \"{$title}\"\nGoal: {$prompt}\n\n"
            .'Evaluate whether this photograph fulfills the challenge goal. Give 2-3 honest, encouraging sentences of specific feedback.';

        $schema = [
            'type' => 'object',
            'required' => ['goal_met', 'feedback'],
            'properties' => [
                'goal_met' => ['type' => 'boolean'],
                'feedback' => ['type' => 'string'],
            ],
        ];

        $result = $this->router->generateJson(
            input: [
                ['type' => 'text', 'text' => $text],
                ['type' => 'image', 'uri' => $imageUrl, 'mime_type' => 'image/jpeg'],
            ],
            systemInstruction: 'You are a fair, encouraging photography mentor evaluating a weekly challenge submission.',
            requiresVision: true,
            responseSchema: $schema,
        );

        $decoded = $this->decodeJson($result->text, 'Model returned non-JSON challenge evaluation.');

        return [
            'goal_met' => (bool) ($decoded['goal_met'] ?? false),
            'feedback' => (string) ($decoded['feedback'] ?? ''),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $raw, string $errorMessage): array
    {
        $text = trim($raw);
        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```(?:json)?\s*/i', '', $text) ?? $text;
            $text = preg_replace('/\s*```$/', '', $text) ?? $text;
            $text = trim($text);
        }

        $decoded = json_decode($text, true);
        if (! is_array($decoded)) {
            throw new GeminiException($errorMessage, 422);
        }

        return $decoded;
    }
}
