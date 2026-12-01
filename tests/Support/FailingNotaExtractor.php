<?php

namespace Tests\Support;

use App\Services\NotaOcr\NotaExtraction;
use App\Services\NotaOcr\NotaExtractionException;
use App\Services\NotaOcr\NotaExtractor;
use App\Services\NotaOcr\NotaImage;

/**
 * Provider AI palsu yang selalu gagal (mis. rate limit), untuk menguji pencatatan kegagalan.
 */
class FailingNotaExtractor implements NotaExtractor
{
    public function __construct(private string $providerName = 'claude', private string $message = 'rate limit') {}

    public function name(): string
    {
        return $this->providerName;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function extract(NotaImage $image): NotaExtraction
    {
        throw new NotaExtractionException($this->message);
    }

    public function testConnection(): void
    {
        throw new NotaExtractionException($this->message);
    }
}
