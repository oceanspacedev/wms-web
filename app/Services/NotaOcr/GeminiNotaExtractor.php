<?php

namespace App\Services\NotaOcr;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Gemini lewat REST generateContent. Skema dikirim di prompt dan jawabannya
 * diminta JSON; hasil yang kurang lengkap tetap aman karena NotaExtraction menganggap kolom hilang = tidak terbaca.
 */
class GeminiNotaExtractor implements NotaExtractor
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

    public function __construct(
        private readonly ?string $apiKey,
        private readonly string $model,
        private readonly int $timeoutSeconds = 90,
    ) {}

    public function name(): string
    {
        return 'gemini';
    }

    public function isConfigured(): bool
    {
        return filled($this->apiKey);
    }

    public function testConnection(): void
    {
        try {
            $response = Http::timeout(20)
                ->withHeaders(['x-goog-api-key' => (string) $this->apiKey])
                ->get('https://generativelanguage.googleapis.com/v1beta/models/'.$this->model);
        } catch (ConnectionException $exception) {
            throw new NotaExtractionException("Gemini tidak bisa dihubungi ({$exception->getMessage()})", previous: $exception);
        }

        if ($response->failed()) {
            throw new NotaExtractionException("Gemini ({$response->status()}): ".str($response->json('error.message') ?? $response->body())->limit(200));
        }
    }

    public function extract(NotaImage $image): NotaExtraction
    {
        $schema = json_encode(NotaPrompt::schema(), JSON_UNESCAPED_SLASHES);

        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->withHeaders(['x-goog-api-key' => (string) $this->apiKey])
                ->post(sprintf(self::ENDPOINT, $this->model), [
                    'systemInstruction' => ['parts' => [['text' => NotaPrompt::system()."\n\nJSON schema:\n".$schema]]],
                    'contents' => [[
                        'role' => 'user',
                        'parts' => [
                            ['inline_data' => ['mime_type' => $image->mimeType, 'data' => $image->base64()]],
                            ['text' => NotaPrompt::userText()],
                        ],
                    ]],
                    'generationConfig' => ['responseMimeType' => 'application/json', 'temperature' => 0],
                ]);
        } catch (ConnectionException $exception) {
            throw new NotaProviderUnavailable("Gemini tidak bisa dihubungi ({$exception->getMessage()})", previous: $exception);
        }

        if ($response->failed()) {
            $message = "Gemini gagal ({$response->status()}): ".str($response->json('error.message') ?? $response->body())->limit(200);

            throw NotaProviderUnavailable::isProviderStatus($response->status())
                ? new NotaProviderUnavailable($message)
                : new NotaExtractionException($message);
        }

        $text = collect($response->json('candidates.0.content.parts', []))
            ->pluck('text')
            ->filter()
            ->implode('');

        $data = json_decode(trim((string) preg_replace('/^```(?:json)?|```$/m', '', $text)), true);

        if (! is_array($data)) {
            $finishReason = $response->json('candidates.0.finishReason') ?? $response->json('promptFeedback.blockReason') ?? '-';

            throw new NotaExtractionException("Jawaban Gemini bukan JSON yang valid (alasan berhenti: {$finishReason}).");
        }

        return NotaExtraction::fromArray($data, $this->name(), (string) ($response->json('modelVersion') ?? $this->model));
    }
}
