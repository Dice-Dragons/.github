<?php

declare(strict_types=1);

/**
 * Dice & Dragons - Automated GitHub Repository Metadata Sync
 *
 * Synchronizes GitHub repository metadata (homepage URL, description, and topics)
 * for all active XenForo add-on repositories in the Dice-Dragons organization
 * from each repository's addon.json and composer.json.
 *
 * 100% native PHP (cURL) - Zero shell/exec dependencies.
 * Works both locally and inside GitHub Actions.
 */

$org = 'Dice-Dragons';
$token = getenv('GH_TOKEN') ?: getenv('GITHUB_TOKEN') ?: null;

$dryRun = strtolower((string)(getenv('DRY_RUN') ?: '')) === 'true';
$targetRepo = trim((string)(getenv('TARGET_REPO') ?: ''));

foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($arg, '--repo=')) {
        $targetRepo = trim(substr($arg, 7));
    }
}

if ($targetRepo !== '' && str_contains($targetRepo, '/')) {
    $parts = explode('/', $targetRepo, 2);
    $targetRepo = trim($parts[1]);
}

echo "==========================================================\n";
echo " Dice & Dragons - GitHub Repository Metadata Sync\n";
echo " Org:     {$org}\n";
echo " Target:  " . ($targetRepo !== '' ? $targetRepo : 'ALL active XF add-on repos') . "\n";
echo " Mode:    " . ($dryRun ? 'DRY RUN (no changes written)' : 'LIVE SYNC') . "\n";
echo " Auth:    " . ($token ? 'Token provided' : 'Anonymous (read-only)') . "\n";
echo "==========================================================\n\n";

if (!$dryRun && ($token === null || $token === '')) {
    fwrite(STDERR, "Error: GH_TOKEN or GITHUB_TOKEN is required for live metadata sync.\n");
    exit(1);
}

$excludeRepos = [
    '.github',
    'Settings',
    'Vorgify',
    'zzzInternal',
    'zzzDD',
    'cv6-AI-Skills',
    'XenForo-AI-Skills',
    'BookList',
    'demo-repository',
];

$defaultTierMap = [
    'EasyWidgets' => 'premium',
    'UserSelfDelete' => 'premium',
    'AvatarStyles' => 'premium',
    'ResourceGallery' => 'premium',
    'Resource-Gallery' => 'premium',
    'RPG' => 'rpg-suite',
    'DiceRoller' => 'rpg-suite',
    'Handout' => 'rpg-suite',
    'BattleMaps' => 'rpg-suite-plus',
    'CharEdit' => 'rpg-suite-plus',
    'SceneBoard' => 'rpg-suite-plus',
    'Shop' => 'standalone',
];

if ($targetRepo !== '') {
    $single = githubApiRequest('GET', "/repos/{$org}/" . rawurlencode($targetRepo), $token);
    if ($single['status'] < 200 || $single['status'] >= 300 || !is_array($single['data'])) {
        fwrite(STDERR, "Error: Could not fetch repository {$org}/{$targetRepo} (HTTP {$single['status']}).\n");
        exit(1);
    }
    $repos = [$single['data']];
} else {
    $repos = fetchAllOrgRepos($org, $token);
    if (empty($repos)) {
        fwrite(STDERR, "Error: Failed to fetch repositories from organization {$org}.\n");
        exit(1);
    }
}

usort($repos, static fn(array $a, array $b): int => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));

$stats = [
    'scanned' => 0,
    'skipped' => 0,
    'unchanged' => 0,
    'updated' => 0,
    'errors' => 0,
];

foreach ($repos as $repo) {
    $repoName = (string)($repo['name'] ?? '');
    if ($repoName === '') {
        continue;
    }

    if (!empty($repo['archived'])) {
        $stats['skipped']++;
        continue;
    }

    if (
        in_array($repoName, $excludeRepos, true)
        || str_starts_with(strtolower($repoName), 'zzz')
        || str_starts_with(strtolower($repoName), '3d')
        || str_starts_with(strtoupper($repoName), 'INT-')
    ) {
        $stats['skipped']++;
        continue;
    }

    $fullName = "{$org}/{$repoName}";

    // Read addon.json from default branch
    $addonJson = fetchRepoJsonFile($fullName, 'addon.json', $token);
    if ($addonJson === null) {
        $stats['skipped']++;
        continue;
    }

    $stats['scanned']++;
    $composerJson = fetchRepoJsonFile($fullName, 'composer.json', $token);

    // 1. Desired homepage URL (only valid XFRM download URLs)
    $currentHomepage = trim((string)($repo['homepage'] ?? ''));
    $desiredHomepage = $currentHomepage;
    $faqUrl = trim((string)($addonJson['faq_url'] ?? ''));
    if ($faqUrl !== '' && preg_match('#^https://forum\.dice-dragons\.de/downloads/[^/]+\.[0-9]+/?$#', $faqUrl)) {
        $desiredHomepage = $faqUrl;
    }

    // 2. Desired description (from addon.json, max 350 chars for GitHub API)
    $currentDescription = trim((string)($repo['description'] ?? ''));
    $desiredDescription = $currentDescription;
    $addonDesc = trim(preg_replace('/\s+/', ' ', (string)($addonJson['description'] ?? '')));
    if ($addonDesc !== '') {
        if (mb_strlen($addonDesc, 'UTF-8') > 350) {
            $addonDesc = rtrim(mb_substr($addonDesc, 0, 347, 'UTF-8')) . '...';
        }
        $desiredDescription = $addonDesc;
    }

    // 3. Desired GitHub topics (without organization name 'dice-dragons')
    $desiredTopics = buildDesiredTopics($repoName, $addonJson, $composerJson, $defaultTierMap);
    $currentTopics = array_values(array_map(
        static fn($t): string => strtolower(trim((string)$t)),
        is_array($repo['topics'] ?? null) ? $repo['topics'] : []
    ));

    $sortedCurrentTopics = $currentTopics;
    $sortedDesiredTopics = $desiredTopics;
    sort($sortedCurrentTopics);
    sort($sortedDesiredTopics);

    $homepageChanged = ($desiredHomepage !== $currentHomepage);
    $descriptionChanged = ($desiredDescription !== $currentDescription);
    $topicsChanged = ($sortedDesiredTopics !== $sortedCurrentTopics);

    if (!$homepageChanged && !$descriptionChanged && !$topicsChanged) {
        $stats['unchanged']++;
        echo "[OK]     {$repoName} — already up to date\n";
        continue;
    }

    echo ($dryRun ? '[DRY]    ' : '[SYNC]   ') . "{$repoName}\n";
    if ($homepageChanged) {
        echo "  homepage:    '" . ($currentHomepage ?: '-') . "' -> '{$desiredHomepage}'\n";
    }
    if ($descriptionChanged) {
        echo "  description: '" . ($currentDescription ?: '-') . "' -> '{$desiredDescription}'\n";
    }
    if ($topicsChanged) {
        echo "  topics:      [" . implode(', ', $currentTopics) . "] -> [" . implode(', ', $desiredTopics) . "]\n";
    }

    if ($dryRun) {
        $stats['updated']++;
        continue;
    }

    $repoOk = true;

    if ($homepageChanged || $descriptionChanged) {
        $patchPayload = [];
        if ($homepageChanged) {
            $patchPayload['homepage'] = $desiredHomepage;
        }
        if ($descriptionChanged) {
            $patchPayload['description'] = $desiredDescription;
        }
        $patchResp = githubApiRequest('PATCH', "/repos/{$fullName}", $token, $patchPayload);
        if ($patchResp['status'] < 200 || $patchResp['status'] >= 300) {
            $repoOk = false;
            $errMsg = is_array($patchResp['data']) ? ($patchResp['data']['message'] ?? json_encode($patchResp['data'])) : $patchResp['raw'];
            echo "  [ERROR]  PATCH /repos/{$fullName} failed (HTTP {$patchResp['status']}): {$errMsg}\n";
        }
    }

    if ($topicsChanged) {
        $topicsResp = githubApiRequest('PUT', "/repos/{$fullName}/topics", $token, ['names' => $desiredTopics]);
        if ($topicsResp['status'] < 200 || $topicsResp['status'] >= 300) {
            $repoOk = false;
            $errMsg = is_array($topicsResp['data']) ? ($topicsResp['data']['message'] ?? json_encode($topicsResp['data'])) : $topicsResp['raw'];
            echo "  [ERROR]  PUT /repos/{$fullName}/topics failed (HTTP {$topicsResp['status']}): {$errMsg}\n";
        }
    }

    if ($repoOk) {
        $stats['updated']++;
    } else {
        $stats['errors']++;
    }
}

echo "\n==========================================================\n";
echo " Summary: scanned={$stats['scanned']}, updated={$stats['updated']}, unchanged={$stats['unchanged']}, skipped={$stats['skipped']}, errors={$stats['errors']}\n";
echo "==========================================================\n";

exit($stats['errors'] > 0 ? 1 : 0);

// ==========================================================================
// Topic & Metadata Helpers
// ==========================================================================

/**
 * @param array<string, mixed> $addonJson
 * @param array<string, mixed>|null $composerJson
 * @param array<string, string> $defaultTierMap
 * @return list<string>
 */
function buildDesiredTopics(string $repoName, array $addonJson, ?array $composerJson, array $defaultTierMap): array
{
    $topics = ['xenforo', 'xenforo-2', 'xenforo-addon'];

    // Determine XF major/minor version tag from addon.json require.XF
    $xfReq = $addonJson['require']['XF'] ?? null;
    $xfMinId = 0;
    if (is_array($xfReq) && isset($xfReq[0]) && is_numeric($xfReq[0])) {
        $xfMinId = (int)$xfReq[0];
    }
    if ($xfMinId >= 2040000) {
        $topics[] = 'xenforo-2-4';
    } else {
        $topics[] = 'xenforo-2-3';
    }

    // Tier tags (aligned with XFRM tagging; rpg-suite-plus excludes premium)
    $tier = '';
    if (is_array($composerJson) && isset($composerJson['extra']['dd-tier']) && is_string($composerJson['extra']['dd-tier'])) {
        $tier = strtolower(trim($composerJson['extra']['dd-tier']));
    }
    if ($tier === '') {
        $tier = $defaultTierMap[$repoName] ?? 'free';
    }

    if ($tier === 'premium') {
        $topics[] = 'premium';
    } elseif ($tier === 'standalone') {
        $topics[] = 'commercial';
    } elseif ($tier === 'rpg-suite') {
        $topics[] = 'rpg';
        $topics[] = 'rpg-suite';
    } elseif ($tier === 'rpg-suite-plus') {
        $topics[] = 'rpg';
        $topics[] = 'rpg-suite';
        $topics[] = 'rpg-suite-plus';
    }

    // Curated keywords from composer.json
    $skipAliases = [
        'xenforo2',
        'xenforo2-addons',
        'xenforo-addons',
        'xenforo-2-addon',
        'dice-dragons',
    ];

    if (is_array($composerJson) && isset($composerJson['keywords']) && is_array($composerJson['keywords'])) {
        foreach ($composerJson['keywords'] as $kw) {
            if (!is_string($kw)) {
                continue;
            }
            $normalized = normalizeGitHubTopic($kw);
            if ($normalized === '' || in_array($normalized, $skipAliases, true)) {
                continue;
            }
            $topics[] = $normalized;
        }
    }

    // Deduplicate while preserving deterministic priority order, cap at GitHub's 20-topic limit
    $unique = [];
    foreach ($topics as $topic) {
        if (!in_array($topic, $unique, true)) {
            $unique[] = $topic;
        }
        if (count($unique) >= 20) {
            break;
        }
    }

    return $unique;
}

function normalizeGitHubTopic(string $raw): string
{
    $s = strtolower(trim($raw));
    $s = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $s);
    $s = preg_replace('/[\s._\/+]+/', '-', $s) ?? '';
    $s = preg_replace('/[^a-z0-9-]/', '', $s) ?? '';
    $s = preg_replace('/-+/', '-', $s) ?? '';
    $s = trim($s, '-');

    if (strlen($s) > 50) {
        $s = rtrim(substr($s, 0, 50), '-');
    }

    return $s;
}

// ==========================================================================
// Native PHP cURL GitHub API Helpers
// ==========================================================================

/**
 * @return list<array<string, mixed>>
 */
function fetchAllOrgRepos(string $org, ?string $token): array
{
    $all = [];
    $page = 1;
    while (true) {
        $resp = githubApiRequest('GET', "/orgs/{$org}/repos?per_page=100&page={$page}", $token);
        if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['data']) || empty($resp['data'])) {
            break;
        }
        foreach ($resp['data'] as $item) {
            if (is_array($item)) {
                $all[] = $item;
            }
        }
        if (count($resp['data']) < 100) {
            break;
        }
        $page++;
    }
    return $all;
}

/**
 * @return array<string, mixed>|null
 */
function fetchRepoJsonFile(string $fullName, string $path, ?string $token): ?array
{
    $resp = githubApiRequest('GET', "/repos/{$fullName}/contents/" . ltrim($path, '/'), $token);
    if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['data']) || empty($resp['data']['content'])) {
        return null;
    }

    $raw = base64_decode(trim((string)$resp['data']['content']));
    if (!is_string($raw) || $raw === '') {
        return null;
    }

    $clean = preg_replace('/,\s*([\}\]])/', '$1', $raw) ?? $raw;
    $decoded = json_decode($clean, true);

    return is_array($decoded) ? $decoded : null;
}

/**
 * @param array<string, mixed>|null $payload
 * @return array{status: int, data: mixed, raw: string}
 */
function githubApiRequest(string $method, string $endpoint, ?string $token, ?array $payload = null): array
{
    $url = 'https://api.github.com/' . ltrim($endpoint, '/');
    $ch = curl_init($url);

    $headers = [
        'User-Agent: Dice-Dragons-Repo-Metadata-Sync/1.0',
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
    ];

    if ($token !== null && $token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
    ];

    if ($payload !== null) {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = $json;
    }

    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $raw = is_string($response) ? $response : '';
    $decoded = $raw !== '' ? json_decode($raw, true) : null;

    return [
        'status' => $httpCode,
        'data' => $decoded,
        'raw' => $raw,
    ];
}
