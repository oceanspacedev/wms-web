<?php

namespace App\Services\NotaOcr;

use App\Models\AppSetting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Pengaturan AI yang bisa diubah dari panel (menu Pengaturan > AI). Hanya satu provider yang aktif;
 * API key & model disimpan per provider supaya bisa ganti-ganti tanpa mengisi ulang.
 * Disimpan di app_settings; API key dienkripsi dengan APP_KEY. Hanya API key yang jatuh ke .env bila kosong;
 * setelan lain memakai DEFAULTS.
 */
class NotaOcrSettings
{
    public const PROVIDER_CLAUDE = 'claude';

    public const PROVIDER_GEMINI = 'gemini';

    /** Tombol dan cron verifikasi nota mati; tidak ada token terpakai. */
    public const MODE_OFF = 'off';

    /** AI hanya jalan saat tombol Verifikasi Nota diklik. */
    public const MODE_MANUAL = 'manual';

    /** Tombol tetap ada, dan cron memproses surat jalan yang belum dibaca. */
    public const MODE_AUTO = 'auto';

    /**
     * Provider yang bisa dipilih. Provider baru = satu entri di sini + satu kelas NotaExtractor yang didaftarkan di AppServiceProvider.
     *
     * @var array<string, array{label: string, models: list<string>, note: ?string}>
     */
    public const PROVIDERS = [
        self::PROVIDER_CLAUDE => [
            'label' => 'Claude',
            'models' => ['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5'],
            'note' => 'Harga per 1 juta token (input / output): Haiku 5.5 $0,10 / $0,50 · Sonnet 5.5 $2 / $10 · Opus 5.5 $4 / $20',
        ],
        self::PROVIDER_GEMINI => [
            'label' => 'Gemini',
            'models' => ['gemini-2.5-flash-lite', 'gemini-2.5-flash', 'gemini-2.5-pro'],
            'note' => null,
        ],
    ];

    private const PREFIX = 'nota_ocr.';

    /** Kunci yang disimpan terenkripsi. */
    private const SECRET_KEYS = ['claude_api_key', 'gemini_api_key'];

    /**
     * @var array<string, string>
     */
    private const DEFAULTS = [
        'mode' => self::MODE_MANUAL,
        'provider' => self::PROVIDER_CLAUDE,
        'claude_model' => 'claude-opus-5-5',
        'claude_effort' => 'medium',
        'gemini_model' => 'gemini-2.5-flash',
        'batch_size' => '10',
        'interval_minutes' => '15',
        'max_failed_attempts' => '3',
    ];

    public function mode(): string
    {
        $mode = (string) $this->get('mode');

        return in_array($mode, [self::MODE_OFF, self::MODE_MANUAL, self::MODE_AUTO], true) ? $mode : self::MODE_MANUAL;
    }

    /** Fitur verifikasi nota (tombol, aksi massal, cron) boleh dipakai. */
    public function isEnabled(): bool
    {
        return $this->mode() !== self::MODE_OFF;
    }

    /** Cron boleh memproses surat jalan otomatis. */
    public function isAutoEnabled(): bool
    {
        return $this->mode() === self::MODE_AUTO;
    }

    /** Satu-satunya provider yang dipakai. */
    public function provider(): string
    {
        $provider = (string) $this->get('provider');

        return array_key_exists($provider, self::PROVIDERS) ? $provider : self::PROVIDER_CLAUDE;
    }

    public function providerLabel(?string $provider = null): string
    {
        return self::PROVIDERS[$provider ?? $this->provider()]['label'] ?? (string) $provider;
    }

    /** Provider aktif sudah punya API key. */
    public function isConfigured(): bool
    {
        return $this->apiKey() !== null;
    }

    public function apiKey(?string $provider = null): ?string
    {
        $provider ??= $this->provider();
        $stored = $this->get("{$provider}_api_key");

        return filled($stored) ? $stored : (config("services.nota_ocr.{$provider}.api_key") ?: null);
    }

    /**
     * Asal API key untuk ditampilkan: "panel", ".env", atau null bila belum ada.
     */
    public function apiKeySource(?string $provider = null): ?string
    {
        $provider ??= $this->provider();

        if (filled($this->get("{$provider}_api_key"))) {
            return 'panel';
        }

        return filled(config("services.nota_ocr.{$provider}.api_key")) ? '.env' : null;
    }

    /**
     * "sk-ant…a1b2" untuk ditampilkan tanpa membuka key utuh.
     */
    public function maskedApiKey(?string $provider = null): ?string
    {
        $key = $this->apiKey($provider);

        return $key === null ? null : mb_substr($key, 0, 6).'…'.mb_substr($key, -4);
    }

    public function model(?string $provider = null): string
    {
        $provider ??= $this->provider();

        return (string) $this->get("{$provider}_model");
    }

    public function claudeEffort(): string
    {
        $effort = (string) $this->get('claude_effort');

        return in_array($effort, ['low', 'medium', 'high', 'xhigh', 'max'], true) ? $effort : 'medium';
    }

    public function batchSize(): int
    {
        return max(1, min(50, (int) $this->get('batch_size')));
    }

    public function intervalMinutes(): int
    {
        return max(1, (int) $this->get('interval_minutes'));
    }

    public function maxFailedAttempts(): int
    {
        return max(1, (int) $this->get('max_failed_attempts'));
    }

    /**
     * Simpan dari form. API key kosong = key lama dipertahankan.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(array $data): void
    {
        if (in_array($data['mode'] ?? null, [self::MODE_OFF, self::MODE_MANUAL, self::MODE_AUTO], true)) {
            $this->set('mode', $data['mode']);
        }

        if (array_key_exists($data['provider'] ?? '', self::PROVIDERS)) {
            $this->set('provider', $data['provider']);
        }

        foreach (['claude_model', 'claude_effort', 'gemini_model', 'batch_size', 'interval_minutes', 'max_failed_attempts'] as $field) {
            if (array_key_exists($field, $data) && filled($data[$field])) {
                $this->set($field, trim((string) $data[$field]));
            }
        }

        foreach (self::SECRET_KEYS as $secret) {
            if (filled($data[$secret] ?? null)) {
                $this->set($secret, trim((string) $data[$secret]));
            }
        }
    }

    public function forgetApiKey(string $provider): void
    {
        AppSetting::setValue(self::PREFIX."{$provider}_api_key", null);
    }

    public function lastRunAt(): ?string
    {
        return $this->get('last_run_at');
    }

    /** Catat waktu putaran cron supaya isDue() menunggu interval berikutnya. */
    public function recordRun(): void
    {
        $this->set('last_run_at', now()->toDateTimeString());
    }

    /** Provider AI menolak atau tidak bisa dihubungi: alasannya tampil di halaman AI sampai ada bacaan yang berhasil. */
    public function recordProviderRefusal(string $message): void
    {
        $this->set('provider_refusal', json_encode(['message' => $message, 'at' => now()->toDateTimeString()], JSON_UNESCAPED_UNICODE));
    }

    public function clearProviderRefusal(): void
    {
        if ($this->get('provider_refusal') !== null) {
            $this->set('provider_refusal', null);
        }
    }

    /**
     * @return array{message: string, at: string}|null
     */
    public function lastProviderRefusal(): ?array
    {
        $refusal = json_decode((string) $this->get('provider_refusal'), true);

        return is_array($refusal) && isset($refusal['message'], $refusal['at']) ? $refusal : null;
    }

    /** Sudah waktunya cron jalan lagi sesuai interval. */
    public function isDue(): bool
    {
        $lastRunAt = $this->lastRunAt();

        return $lastRunAt === null || now()->diffInMinutes($lastRunAt, absolute: true) >= $this->intervalMinutes() - 0.5;
    }

    private function get(string $key): ?string
    {
        $value = AppSetting::getValue(self::PREFIX.$key);

        if ($value === null || $value === '') {
            return self::DEFAULTS[$key] ?? null;
        }

        if (! in_array($key, self::SECRET_KEYS, true)) {
            return $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            // APP_KEY berganti: key lama tidak bisa dibaca, anggap belum diisi
            return null;
        }
    }

    private function set(string $key, ?string $value): void
    {
        if ($value !== null && in_array($key, self::SECRET_KEYS, true)) {
            $value = Crypt::encryptString($value);
        }

        AppSetting::setValue(self::PREFIX.$key, $value);
    }
}
