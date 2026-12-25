<?php

namespace App\Services\Ai;

use App\Services\AiErrorAlerts;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Text to speech: NeuronAI (POST {url}/tts/synthesize, NEURONAI_API_KEY with the tts:write permission), billed per
 * character. Returns Ogg Opus, which Telegram shows as a voice message.
 */
class SpeechSynthesizer
{
    /** Longer answers are not offered as voice (about two minutes of speech). */
    public const MAX_CHARS = 1500;

    private const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(private AiErrorAlerts $alerts) {}

    public function available(): bool
    {
        return filled(config('services.neuronai.key'));
    }

    public function voice(): string
    {
        return trim((string) config('services.neuronai.tts_voice')) ?: 'rustam';
    }

    /** Can this text be offered as a voice message? */
    public function canSpeak(string $text): bool
    {
        $spoken = self::spoken($text);

        return $this->available() && preg_match('/[\p{L}\p{N}]/u', $spoken) === 1 && mb_strlen($spoken) <= self::MAX_CHARS;
    }

    /**
     * What is read aloud: no links (a plain "mylabel.uz" stays), emoji or list marks; sizes as said ("58*40" → "58 на 40");
     * [brackets] would be read by NeuronAI as emotion tags.
     */
    public static function spoken(string $text, string $language = 'ru'): string
    {
        $by = ['uz' => ' ga ', 'en' => ' by '][$language] ?? ' на ';
        foreach ([
            '~(?:https?://|www\.)[^\s,;()<>«»"]*[^\s,;()<>«»".!?:]~iu' => ' ',
            '~\b[a-z0-9-]+(?:\.[a-z0-9-]+)+/[^\s,;()<>«»"]*[^\s,;()<>«»".!?:]~iu' => ' ', // mylabel.uz/shop
            '/(?<=\d)[ \t]*[*×xXхХ][ \t]*(?=\d)/u' => $by,
            '/[ \t]*[→⇒➡]\x{FE0F}?[ \t]*/u' => ', ',
            '/[\x{1F000}-\x{1FAFF}\x{2190}-\x{21FF}\x{2300}-\x{23FF}\x{25A0}-\x{27BF}\x{2B00}-\x{2BFF}\x{2139}\x{20E3}\x{FE0F}\x{200D}]/u' => '',
            '/^[ \t]*[•*–—-][ \t]+/mu' => '',
            '/\([ \t]*\)/u' => '',
        ] as $pattern => $with) {
            $text = preg_replace($pattern, $with, $text) ?? $text;
        }
        $text = strtr($text, ['[' => '(', ']' => ')', '*' => '', '`' => '']);

        return trim(preg_replace(['/[ \t]+/u', '/ (?=[.,;:!?)])/u', '/\s*\n\s*/u'], [' ', '', "\n"], $text) ?? $text);
    }

    /** The voice message (Ogg Opus), or null when it could not be made (admins alerted). */
    public function synthesize(string $text, string $language, string $idempotencyKey): ?string
    {
        if (! $this->canSpeak($text)) {
            return null;
        }
        $language = in_array($language, ['uz', 'ru', 'en'], true) ? $language : 'ru';
        $body = ['text' => self::spoken($text, $language), 'voice_id' => $this->voice(), 'format' => 'opus', 'language' => $language];
        try {
            // The same text asked for again (a second press) is replayed by NeuronAI instead of being made again.
            $response = Http::withToken(config('services.neuronai.key'))->withHeaders(['Idempotency-Key' => $idempotencyKey.'-'.md5(json_encode($body))])
                ->timeout(60)->connectTimeout(10)->withoutRedirecting()->post(config('services.neuronai.url').'/tts/synthesize', $body);
        } catch (Throwable $e) {
            return $this->fail('Text to speech: NeuronAI did not respond', $e->getMessage());
        }
        if (! $response->successful()) {
            $code = $response->json('error.code');
            $code = is_string($code) && preg_match('/\A[a-z0-9_]{1,40}\z/', $code) ? " ({$code})" : '';
            $message = $response->json('error.message');

            return $this->fail("Text to speech: NeuronAI HTTP {$response->status()}{$code}", is_string($message) ? $message : mb_substr($response->body(), 0, 500));
        }
        $audio = $response->body();
        if (strlen($audio) > self::MAX_BYTES || VoiceTranscriber::oggSeconds($audio) === null) {
            return $this->fail('Text to speech: NeuronAI sent no voice file', 'Content-Type: '.mb_substr($response->header('Content-Type'), 0, 100));
        }

        return $audio;
    }

    private function fail(string $reason, string $details): null
    {
        $details = AiErrorAlerts::withoutSecrets($details, config('services.neuronai.key'));
        Log::warning($reason, ['error' => mb_substr($details, 0, 500)]);
        $this->alerts->report($reason, $details, 'Sales assistant', model: 'neuronai-tts');

        return null;
    }
}
