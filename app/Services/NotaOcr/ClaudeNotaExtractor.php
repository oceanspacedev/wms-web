<?php

namespace App\Services\NotaOcr;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Core\Exceptions\APIStatusException;
use Psr\Http\Client\ClientInterface;

/**
 * Claude lewat SDK resmi Anthropic, dengan structured output supaya jawabannya selalu JSON sesuai skema.
 * Model yang mendukungnya memakai server-side fallback bila menolak membaca foto.
 */
class ClaudeNotaExtractor implements NotaExtractor
{
    /** Model yang menerima parameter fallbacks; model lain (mis. Haiku) menolaknya. */
    private const SERVER_FALLBACK_MODELS = ['claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'];

    public function __construct(
        private readonly ?string $apiKey,
        private readonly string $model,
        private readonly string $effort = 'medium',
        private readonly float $timeoutSeconds = 120,
        /** Hanya untuk test: HTTP client pengganti supaya tidak ada request ke api.anthropic.com. */
        private readonly ?ClientInterface $transporter = null,
    ) {}

    public function name(): string
    {
        return 'claude';
    }

    public function isConfigured(): bool
    {
        return filled($this->apiKey);
    }

    public function testConnection(): void
    {
        try {
            $this->client()->models->retrieve($this->model);
        } catch (AnthropicException $exception) {
            throw $this->failure($exception);
        }
    }

    public function extract(NotaImage $image): NotaExtraction
    {
        $client = $this->client();

        $params = [
            'maxTokens' => 16000,
            'model' => $this->model,
            'system' => NotaPrompt::system(),
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $image->mimeType, 'data' => $image->base64()]],
                    ['type' => 'text', 'text' => NotaPrompt::userText()],
                ],
            ]],
            'outputConfig' => [
                'effort' => $this->effort,
                'format' => ['type' => 'json_schema', 'schema' => NotaPrompt::schema()],
            ],
        ];

        if (in_array($this->model, self::SERVER_FALLBACK_MODELS, true)) {
            $params['betas'] = ['server-side-fallback-2026-07-01'];
            $params['fallbacks'] = 'default';
        }

        try {
            $message = $client->beta->messages->create(...$params);
        } catch (AnthropicException $exception) {
            throw $this->failure($exception);
        }

        if ($message->stopReason === 'refusal') {
            throw new NotaExtractionException('Claude menolak membaca foto ini.');
        }

        if ($message->stopReason === 'max_tokens') {
            throw new NotaExtractionException('Jawaban Claude terpotong (max_tokens).');
        }

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);

                if (! is_array($data)) {
                    throw new NotaExtractionException('Jawaban Claude bukan JSON yang valid.');
                }

                return NotaExtraction::fromArray($data, $this->name(), (string) $message->model);
            }
        }

        throw new NotaExtractionException('Jawaban Claude tidak berisi teks.');
    }

    /**
     * Pesan yang bisa dibaca admin: "Claude (401): invalid x-api-key", bukan judul exception SDK beserta body JSON-nya.
     * Penolakan provider dan koneksi putus jadi NotaProviderUnavailable; selebihnya masalah foto yang dikirim.
     */
    private function failure(AnthropicException $exception): NotaExtractionException
    {
        if ($exception instanceof APIStatusException) {
            $message = "Claude ({$exception->status}): ".($exception->getAPIMessage() ?? 'permintaan ditolak');

            return NotaProviderUnavailable::isProviderStatus((int) $exception->status)
                ? new NotaProviderUnavailable($message, previous: $exception)
                : new NotaExtractionException($message, previous: $exception);
        }

        return new NotaProviderUnavailable('Claude tidak bisa dihubungi. Periksa koneksi server ke api.anthropic.com.', previous: $exception);
    }

    private function client(): Client
    {
        return new Client(apiKey: $this->apiKey, requestOptions: array_filter([
            'timeout' => $this->timeoutSeconds,
            'maxRetries' => 2,
            'transporter' => $this->transporter,
        ], fn (mixed $option): bool => $option !== null));
    }
}
