<?php

namespace App\Integrations\Gemini;

/**
 * One-shot label reader for the mobile capture flow: photo in, a best-guess
 * kind plus pre-filled form fields out. Never persists anything itself.
 */
class CaptureGeminiAI
{
    public const KINDS = ['wine', 'beer', 'spirit', 'book', 'unknown'];

    /** @var array<string, list<string>> */
    public const FIELDS = [
        'wine' => ['name', 'producer_name', 'vintage', 'wine_type', 'region_name', 'country'],
        'beer' => ['name', 'brewery', 'style', 'abv', 'ibu', 'format'],
        'spirit' => ['name', 'producer', 'category', 'age_statement', 'abv', 'region', 'country'],
        'book' => ['title', 'author', 'isbn', 'publish_year'],
        'unknown' => [],
    ];

    private const NUMERIC = ['vintage', 'abv', 'ibu', 'publish_year'];

    public function __construct(
        private readonly GeminiModelRouter $router,
    ) {}

    /**
     * @return array{kind: string, confidence: float, fields: array<string, string|int|float|null>, model: string}
     */
    public function identify(string $imageUrl, string $mimeType, ?string $hint = null): array
    {
        $result = $this->router->generateJson(
            input: [
                ['type' => 'text', 'text' => $this->prompt($hint)],
                ['type' => 'image', 'uri' => $imageUrl, 'mime_type' => $mimeType],
            ],
            systemInstruction: $this->systemInstruction(),
            requiresVision: true,
            responseSchema: self::responseSchema(),
        );

        return [...$this->parse($result->text, $hint), 'model' => $result->modelId];
    }

    /**
     * @return array<string, mixed>
     */
    public static function responseSchema(): array
    {
        $fields = [];
        foreach (array_unique(array_merge(...array_values(self::FIELDS))) as $key) {
            $fields[$key] = ['type' => [in_array($key, self::NUMERIC, true) ? 'number' : 'string', 'null']];
        }

        return [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string', 'enum' => self::KINDS],
                'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                'fields' => ['type' => 'object', 'properties' => $fields],
            ],
            'required' => ['kind', 'confidence', 'fields'],
        ];
    }

    /**
     * @return array{kind: string, confidence: float, fields: array<string, string|int|float|null>}
     */
    public function parse(string $text, ?string $hint = null): array
    {
        $json = $this->decode($text) ?? [];

        $kind = is_string($json['kind'] ?? null) ? strtolower($json['kind']) : 'unknown';
        if (! in_array($kind, self::KINDS, true)) {
            $kind = $hint !== null && in_array($hint, self::KINDS, true) ? $hint : 'unknown';
        }

        $confidence = is_numeric($json['confidence'] ?? null) ? (float) $json['confidence'] : 0.0;
        $confidence = max(0.0, min(1.0, $confidence));

        $raw = is_array($json['fields'] ?? null) ? $json['fields'] : [];
        $fields = [];
        foreach (self::FIELDS[$kind] as $key) {
            $value = $raw[$key] ?? null;
            if (in_array($key, self::NUMERIC, true)) {
                $fields[$key] = is_numeric($value) ? $value + 0 : null;
            } else {
                $fields[$key] = is_scalar($value) && trim((string) $value) !== ''
                    ? mb_substr(trim((string) $value), 0, 255)
                    : null;
            }
        }

        return ['kind' => $kind, 'confidence' => $confidence, 'fields' => $fields];
    }

    private function systemInstruction(): string
    {
        $shape = json_encode(self::FIELDS, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return <<<TXT
You read product labels and book covers from a single phone photo for a personal collection app.
Decide what the photo shows: a wine bottle, a beer (can/bottle/tap badge), a spirit bottle, or a book.
Only report text you can actually read or confidently infer from the label. Use null for anything unclear.
Never invent vintages, ABV or ISBNs.

Return ONLY a JSON object:
{"kind": "wine|beer|spirit|book|unknown", "confidence": 0.0-1.0, "fields": { ... }}

Allowed field keys per kind:
{$shape}

wine_type is one of red, white, rosé, sparkling, dessert, fortified, orange.
format (beer) is one of can, bottle, draught.
category (spirit) is a short family name such as whisky, gin, rum, tequila, brandy, vodka, liqueur.
TXT;
    }

    private function prompt(?string $hint): string
    {
        $hintLine = $hint !== null
            ? "The owner says this is probably a {$hint}; prefer that kind unless the photo clearly shows otherwise."
            : 'No hint was given.';

        return "Identify the item in this photo and pre-fill its fields.\n{$hintLine}";
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $text): ?array
    {
        $text = trim($text);
        if (str_starts_with($text, '```')) {
            $text = trim((string) preg_replace(['/^```(?:json)?\s*/i', '/\s*```$/'], '', $text));
        }

        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/\{.*\}/s', $text, $m) === 1) {
            $decoded = json_decode($m[0], true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }
}
