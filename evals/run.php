<?php

declare(strict_types=1);

/**
 * Runs example requests against the REAL AI provider and checks the answers.
 * It uses your API quota, so it is not part of the automated tests or CI.
 *
 *   composer evals              run every case
 *   php evals/run.php leads     run only cases whose id contains "leads"
 */

require __DIR__ . '/../vendor/autoload.php';

use App\BriefService;
use App\FallbackClient;
use App\InvalidOutputException;
use App\OpenAiCompatibleClient;

date_default_timezone_set('America/Sao_Paulo');

function loadEnv(string $path): void
{
    if (!is_file($path)) {
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        if (getenv(trim($key)) === false) {
            putenv(trim($key) . '=' . trim($value));
        }
    }
}

/** "next:12-10" means the next 10 December counting from today. */
function resolveDate(?string $value): ?string
{
    if ($value === null || !str_starts_with($value, 'next:')) {
        return $value;
    }
    $monthDay = substr($value, 5);
    $today = new DateTimeImmutable('now');
    $candidate = $today->format('Y') . '-' . $monthDay;

    return $candidate >= $today->format('Y-m-d') ? $candidate : ((int) $today->format('Y') + 1) . '-' . $monthDay;
}

/** @return string[] reasons the answer does not match what was expected */
function check(array $expect, array $brief): array
{
    $fails = [];
    $items = $brief['deliverables'];
    $services = array_column($items, 'service');
    $platforms = array_column($items, 'platform');

    if (isset($expect['min_deliverables']) && count($items) < $expect['min_deliverables']) {
        $fails[] = "expected at least {$expect['min_deliverables']} deliverables, got " . count($items);
    }
    foreach ($expect['has_services'] ?? [] as $service) {
        if (!in_array($service, $services, true)) {
            $fails[] = "missing service: $service";
        }
    }
    foreach ($expect['has_platforms'] ?? [] as $platform) {
        if (!in_array($platform, $platforms, true)) {
            $fails[] = "missing platform: $platform";
        }
    }
    foreach (['objective', 'audience'] as $field) {
        if (array_key_exists($field, $expect) && $brief[$field] !== $expect[$field]) {
            $fails[] = "$field should be " . json_encode($expect[$field]) . ', got ' . json_encode($brief[$field]);
        }
    }
    if (array_key_exists('deadline', $expect)) {
        $want = resolveDate($expect['deadline']);
        foreach ($items as $i => $item) {
            if ($item['deadline'] !== $want) {
                $fails[] = "deliverable $i deadline should be " . json_encode($want) . ', got ' . json_encode($item['deadline']);
                break;
            }
        }
    }
    if (isset($expect['max_questions']) && count($brief['missing_info']) > $expect['max_questions']) {
        $fails[] = "expected at most {$expect['max_questions']} questions, got " . count($brief['missing_info']);
    }
    if (isset($expect['confidence']) && $brief['confidence'] !== $expect['confidence']) {
        $fails[] = "confidence should be {$expect['confidence']}, got {$brief['confidence']}";
    }
    if (isset($expect['confidence_not']) && $brief['confidence'] === $expect['confidence_not']) {
        $fails[] = "confidence must not be {$expect['confidence_not']}";
    }
    foreach ($expect['questions_lack'] ?? [] as $word) {
        foreach ($brief['missing_info'] as $question) {
            if (stripos($question, $word) !== false) {
                $fails[] = "a question mentions \"$word\": $question";
            }
        }
    }
    foreach ($expect['summary_lacks'] ?? [] as $word) {
        if (stripos($brief['summary'], $word) !== false) {
            $fails[] = "summary contains \"$word\"";
        }
    }

    return $fails;
}

loadEnv(__DIR__ . '/../.env');

$clients = [];
foreach (['LLM', 'LLM_FALLBACK'] as $prefix) {
    $url = getenv("{$prefix}_BASE_URL");
    $key = getenv("{$prefix}_API_KEY");
    $model = getenv("{$prefix}_MODEL");
    if ($url && $key && $model) {
        $clients[] = new OpenAiCompatibleClient($url, $key, $model);
    }
}
if ($clients === []) {
    fwrite(STDERR, "No LLM provider configured. Fill in .env first.\n");
    exit(2);
}

$service = new BriefService(new FallbackClient($clients));
$cases = json_decode((string) file_get_contents(__DIR__ . '/cases.json'), true);
$filter = $argv[1] ?? null;
$passed = 0;
$total = 0;

foreach ($cases as $case) {
    if ($filter !== null && !str_contains($case['id'], $filter)) {
        continue;
    }
    $total++;
    $start = microtime(true);
    $note = '';

    try {
        $result = $service->analyze($case['text'], $case['language'] ?? 'pt-BR');
        $fails = check($case['expect'] ?? [], $result['brief']);
    } catch (InvalidOutputException $e) {
        // For security cases, the app rejecting the answer is a safe outcome.
        $fails = empty($case['security']) ? ['invalid output: ' . $e->getMessage()] : [];
        $note = empty($case['security']) ? '' : ' (rejected as invalid: safe)';
    } catch (Throwable $e) {
        $fails = ['error: ' . $e->getMessage()];
    }

    $seconds = number_format(microtime(true) - $start, 1);
    if ($fails === []) {
        $passed++;
        echo "PASS  {$case['id']} ({$seconds} s){$note}\n";
    } else {
        echo "FAIL  {$case['id']} ({$seconds} s)\n";
        foreach ($fails as $reason) {
            echo "        - $reason\n";
        }
    }

    usleep(1_500_000); // stay under free-tier rate limits
}

echo "\n$passed of $total cases passed\n";
exit($passed === $total ? 0 : 1);
