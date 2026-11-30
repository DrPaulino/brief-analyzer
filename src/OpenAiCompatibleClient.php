<?php

declare(strict_types=1);

namespace App;

/** Works with any provider that exposes the OpenAI chat completions format. */
final class OpenAiCompatibleClient implements LlmClient
{
    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private string $model,
        private int $timeoutSeconds = 30,
    ) {
    }

    public function complete(string $system, string $user): LlmResult
    {
        $body = [
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'temperature' => 0.2,
            'response_format' => ['type' => 'json_object'],
        ];

        $last = null;
        foreach ([0, 1] as $attempt) {
            try {
                return $this->send((string) json_encode($body, JSON_UNESCAPED_UNICODE));
            } catch (LlmException $e) {
                $last = $e;
                if (!$this->isRetryable($e)) {
                    throw $e;
                }
                if (str_contains($e->getMessage(), 'json_validate_failed')) {
                    // The provider's JSON mode rejected the answer. Retry without it:
                    // BriefValidator checks the output anyway.
                    unset($body['response_format']);
                }
                usleep(800_000); // wait 0.8 s before the second attempt
            }
        }

        throw $last;
    }

    private function isRetryable(LlmException $e): bool
    {
        return $e->httpStatus === 0
            || $e->httpStatus === 429
            || $e->httpStatus >= 500
            || str_contains($e->getMessage(), 'json_validate_failed');
    }

    private function send(string $payload): LlmResult
    {
        $ch = curl_init(rtrim($this->baseUrl, '/') . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->apiKey,
            ],
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            throw new LlmException($this->model . ': network error: ' . $error);
        }
        if ($status >= 400) {
            // Only the error code or status is kept, never the body: it can echo client text.
            $decoded = json_decode((string) $body, true);
            $err = is_array($decoded) ? ($decoded['error'] ?? ($decoded[0]['error'] ?? [])) : [];
            $code = is_array($err) ? ($err['status'] ?? $err['code'] ?? null) : null;
            throw new LlmException(
                $this->model . ': HTTP ' . $status . ($code ? " ($code)" : ''),
                $status
            );
        }

        $data = json_decode((string) $body, true);
        $text = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($text) || $text === '') {
            throw new LlmException($this->model . ': empty response', $status);
        }

        return new LlmResult($text, $this->model);
    }
}
