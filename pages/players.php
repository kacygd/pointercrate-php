<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

function pointercrate_beaten_score(int $position): float
{
    return demonlist_beaten_score($position);
}

function pointercrate_score(int $position, int $requirement, int $progress): float
{
    return demonlist_score($position, $requirement, $progress);
}

function format_stats_items(array $items): string
{
    if ($items === []) {
        return t('common.none');
    }

    return implode(' - ', $items);
}

function render_stats_demon_links(array $demons, bool $useLabel = false): string
{
    if ($demons === []) {
        return e(t('common.none'));
    }

    $parts = [];
    foreach ($demons as $demon) {
        if (!is_array($demon)) {
            continue;
        }

        $name = trim((string) ($demon['name'] ?? ''));
        if ($name === '') {
            continue;
        }

        $position = isset($demon['position']) ? (int) $demon['position'] : null;
        $label = $name;
        if (!$useLabel && $position !== null && $position > 0) {
            $label = '#' . $position . ' ' . $name;
        }
        if ($useLabel) {
            $label = trim((string) ($demon['label'] ?? $label));
        }

        $url = trim((string) ($demon['url'] ?? ''));
        $isMain = !empty($demon['is_main']);
        if ($url !== '') {
            $class = 'link stats-demon-link'
                . ($isMain ? ' stats-demon-link-main' : '')
                . (!empty($demon['is_ratedplus_only']) ? ' ratedplus-only-link' : '');
            $parts[] = '<a class="' . $class . '" href="' . e($url) . '">' . e($label) . '</a>';
        } elseif ($isMain) {
            $parts[] = '<span class="stats-demon-link-main">' . e($label) . '</span>';
        } else {
            $parts[] = e($label);
        }
    }

    if ($parts === []) {
        return e(t('common.none'));
    }

    return implode(' - ', $parts);
}

$pdo = db();
$activeList = demonlist_active_list();
$ratedPlusEnabled = demonlist_ratedplus_enabled();
$activePointsColumn = $activeList === 'ratedplus' ? 'ratedplus_points' : 'points';

$hasBonusPointsColumn = false;
try {
    $hasBonusPointsColumn = (bool) $pdo->query(
        "SELECT COUNT(*)
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = 'users'
           AND column_name = 'bonus_points'"
    )->fetchColumn();
} catch (Throwable) {
    $hasBonusPointsColumn = false;
}

$hasUserBannedColumn = users_has_is_banned_column($pdo);
$userSelectFields = [
    'id',
    'username',
    users_has_display_name_column($pdo) ? 'display_name' : 'NULL AS display_name',
    'country_code',
    'role',
    $activePointsColumn . ' AS points',
    $hasBonusPointsColumn ? 'bonus_points' : '0.00 AS bonus_points',
    $hasUserBannedColumn ? 'is_banned' : '0 AS is_banned',
];
$userSelect = 'SELECT ' . implode(', ', $userSelectFields) . ' FROM users ORDER BY username ASC';

$users = $pdo->query($userSelect)->fetchAll();

$hasPublisherUserIdColumn = false;
$hasVerifierUserIdColumn = false;
$hasCreatorMoreColumn = false;
try {
    $claimColStmt = $pdo->query(
        "SELECT column_name
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = 'demons'
           AND column_name IN ('creator_more', 'publisher_user_id', 'verifier_user_id')"
    );
    foreach ($claimColStmt->fetchAll(PDO::FETCH_COLUMN) as $columnName) {
        $columnName = strtolower((string) $columnName);
        if ($columnName === 'creator_more') {
            $hasCreatorMoreColumn = true;
        }
        if ($columnName === 'publisher_user_id') {
            $hasPublisherUserIdColumn = true;
        }
        if ($columnName === 'verifier_user_id') {
            $hasVerifierUserIdColumn = true;
        }
    }
} catch (Throwable) {
    $hasCreatorMoreColumn = false;
    $hasPublisherUserIdColumn = false;
    $hasVerifierUserIdColumn = false;
}

$demonSelectFields = [
    'id',
    'name',
    'position',
    'rated_position',
    'rated',
    'requirement',
    'legacy',
    'creator',
    $hasCreatorMoreColumn ? 'creator_more' : 'NULL AS creator_more',
    'publisher',
    'verifier',
    $hasPublisherUserIdColumn ? 'publisher_user_id' : 'NULL AS publisher_user_id',
    $hasVerifierUserIdColumn ? 'verifier_user_id' : 'NULL AS verifier_user_id',
];
$demons = $pdo->query('SELECT ' . implode(', ', $demonSelectFields) . '
                       FROM demons
                       ORDER BY position ASC')->fetchAll();
$demons = demonlist_apply_list_context($demons, $activeList);

$records = db()->query('SELECT demon_id, player, progress, enjoyment
                        FROM completions
                        ORDER BY created_at DESC')->fetchAll();

$demonById = [];
foreach ($demons as $demon) {
    $demonId = (int) $demon['id'];
    $demonById[$demonId] = $demon;
}

$playersByKey = [];
$usersById = [];

$ensurePlayer = static function (string $rawName) use (&$playersByKey): ?string {
    $name = trim($rawName);
    if ($name === '') {
        return null;
    }

    $key = strtolower($name);
    if (!isset($playersByKey[$key])) {
        $playersByKey[$key] = [
            'key' => $key,
            'user_id' => null,
            'has_account' => false,
            'username' => $name,
            'display_name' => $name,
            'country_code' => null,
            'role' => 'player',
            'is_banned' => false,
            'stored_points' => 0.0,
            'bonus_points' => 0.0,
            'points' => 0.0,
            'score' => 0.0,
            'rank' => null,
            'total_records' => 0,
            'total_progress_records' => 0,
            'total_completions' => 0,
            'enjoyment_total' => 0,
            'enjoyment_count' => 0,
            'completion_scores' => [],
            'main_records' => 0,
            'extended_records' => 0,
            'legacy_records' => 0,
            'hardest_demon' => null,
            'hardest_position' => null,
            'hardest_score' => 0.0,
            'completed' => [],
            'main_completed' => [],
            'extended_completed' => [],
            'legacy_completed' => [],
            'progress_on' => [],
            'demons_created' => [],
            'demons_published' => [],
            'demons_verified' => [],
        ];
    }

    return $key;
};

$updateHardest = static function (array &$player, string $demonName, int $position, float $score): void {
    $hardestScore = (float) ($player['hardest_score'] ?? 0.0);
    $hardestPosition = $player['hardest_position'] !== null
        ? (int) $player['hardest_position']
        : null;

    $isBetter = $score > $hardestScore;
    if (!$isBetter && abs($score - $hardestScore) < 0.00001) {
        $isBetter = $hardestPosition === null || $position < $hardestPosition;
    }

    if ($isBetter) {
        $player['hardest_score'] = $score;
        $player['hardest_position'] = $position;
        $player['hardest_demon'] = $demonName;
    }
};

foreach ($users as $user) {
    $username = trim((string) ($user['username'] ?? ''));
    $key = $ensurePlayer($username);
    if ($key === null) {
        continue;
    }

    $userId = (int) ($user['id'] ?? 0) > 0 ? (int) $user['id'] : null;
    $playersByKey[$key]['user_id'] = $userId;
    if ($userId !== null) {
        $usersById[$userId] = $username;
    }
    $playersByKey[$key]['has_account'] = true;
    $playersByKey[$key]['username'] = $username;
    $playersByKey[$key]['display_name'] = user_display_name_from_row($user);
    $playersByKey[$key]['country_code'] = normalize_country_code((string) ($user['country_code'] ?? ''));
    $playersByKey[$key]['role'] = (string) ($user['role'] ?? 'player');
    $playersByKey[$key]['is_banned'] = (int) ($user['is_banned'] ?? 0) === 1;
    $playersByKey[$key]['stored_points'] = round((float) ($user['points'] ?? 0.0), 2);
    $playersByKey[$key]['bonus_points'] = round((float) ($user['bonus_points'] ?? 0.0), 2);
    $playersByKey[$key]['points'] = (float) $playersByKey[$key]['stored_points'];
}

foreach ($demons as $demon) {
    $demonId = (int) $demon['id'];
    $demonName = (string) $demon['name'];
    $demonPosition = (int) $demon['position'];
    $legacy = (int) $demon['legacy'] === 1;
    $isRankedEntry = demonlist_is_ranked_entry($demonPosition, $legacy);
    $isMainDemon = demonlist_list_bucket($demonPosition, $legacy) === 'main';
    $isRatedPlusOnly = $activeList === 'ratedplus' && (int) ($demon['rated'] ?? 0) !== 1;
    $demonItem = [
        'id' => $demonId,
        'name' => $demonName,
        'position' => $demonPosition,
        'is_main' => $isMainDemon,
        'is_ratedplus_only' => $isRatedPlusOnly,
        'url' => demonlist_list_url((string) $demonPosition, $activeList),
    ];

    $creatorNames = demon_creator_names($demon);
    if ($creatorNames === []) {
        $fallbackCreator = trim((string) ($demon['publisher'] ?? ''));
        if ($fallbackCreator !== '') {
            $creatorNames[] = $fallbackCreator;
        }
    }

    foreach ($creatorNames as $creator) {
        $creatorKey = $ensurePlayer($creator);
        if ($creatorKey !== null) {
            $playersByKey[$creatorKey]['demons_created'][$demonId] = $demonItem;
        }
    }

    $publisherUserId = (int) ($demon['publisher_user_id'] ?? 0);
    if ($publisherUserId > 0 && isset($usersById[$publisherUserId]) && $isRankedEntry) {
        $publisherKey = $ensurePlayer((string) $usersById[$publisherUserId]);
        if ($publisherKey !== null) {
            $playersByKey[$publisherKey]['demons_published'][$demonId] = $demonItem;
        }
    }

    $verifierUserId = (int) ($demon['verifier_user_id'] ?? 0);
    $verifierKey = null;
    if ($verifierUserId > 0 && isset($usersById[$verifierUserId])) {
        $verifierKey = $ensurePlayer((string) $usersById[$verifierUserId]);
    } else {
        $verifierName = trim((string) ($demon['verifier'] ?? ''));
        if ($verifierName !== '') {
            $verifierKey = $ensurePlayer($verifierName);
        }
    }

    if ($verifierKey !== null) {
        $playersByKey[$verifierKey]['demons_verified'][$demonId] = $demonItem;
    }
}

foreach ($records as $record) {
    $playerName = trim((string) ($record['player'] ?? ''));
    $key = $ensurePlayer($playerName);
    if ($key === null) {
        continue;
    }

    $demonId = (int) ($record['demon_id'] ?? 0);
    if ($demonId < 1 || !isset($demonById[$demonId])) {
        continue;
    }

    $demon = $demonById[$demonId];
    $demonName = (string) $demon['name'];
    $position = (int) $demon['position'];
    $requirement = (int) $demon['requirement'];
    $legacy = (int) $demon['legacy'] === 1;
    $isRankedEntry = demonlist_is_ranked_entry($position, $legacy);
    $isRatedPlusOnly = $activeList === 'ratedplus' && (int) ($demon['rated'] ?? 0) !== 1;

    $progress = (int) ($record['progress'] ?? 0);
    if ($progress < $requirement) {
        continue;
    }

    $score = $isRankedEntry ? pointercrate_score($position, $requirement, $progress) : 0.0;

    $playersByKey[$key]['total_records']++;
    if ($record['enjoyment'] !== null) {
        $enjoyment = (int) $record['enjoyment'];
        if ($enjoyment >= 0 && $enjoyment <= 10) {
            $playersByKey[$key]['enjoyment_total'] += $enjoyment;
            $playersByKey[$key]['enjoyment_count']++;
        }
    }
    if ($isRankedEntry) {
        $playersByKey[$key]['score'] += $score;
        $existingScore = (float) ($playersByKey[$key]['completion_scores'][$demonId] ?? 0.0);
        if ($score > $existingScore) {
            $playersByKey[$key]['completion_scores'][$demonId] = $score;
        }
    }

    $listBucket = demonlist_list_bucket($position, $legacy);
    if ($progress >= 100) {
        $playersByKey[$key]['total_completions']++;
        if ($listBucket === 'main') {
            $playersByKey[$key]['main_records']++;
        } elseif ($listBucket === 'extended') {
            $playersByKey[$key]['extended_records']++;
        } else {
            $playersByKey[$key]['legacy_records']++;
        }

        $completionItem = [
            'id' => $demonId,
            'name' => $demonName,
            'position' => $position,
            'is_main' => $listBucket === 'main',
            'is_ratedplus_only' => $isRatedPlusOnly,
            'url' => demonlist_list_url((string) $position, $activeList),
        ];
        $playersByKey[$key]['completed'][$demonId] = $completionItem;
        if ($listBucket === 'main') {
            $playersByKey[$key]['main_completed'][$demonId] = $completionItem;
        } elseif ($listBucket === 'extended') {
            $playersByKey[$key]['extended_completed'][$demonId] = $completionItem;
        } else {
            $playersByKey[$key]['legacy_completed'][$demonId] = $completionItem;
        }

        if ($position > 0) {
            $completionHardestScore = pointercrate_score($position, $requirement, 100);
            $updateHardest($playersByKey[$key], $demonName, $position, $completionHardestScore);
        }
    } else {
        $playersByKey[$key]['total_progress_records']++;
        $playersByKey[$key]['progress_on'][$demonId] = [
            'id' => $demonId,
            'name' => $demonName,
            'position' => $position,
            'is_main' => $listBucket === 'main',
            'is_ratedplus_only' => $isRatedPlusOnly,
            'label' => $demonName . ' (' . $progress . '%)',
            'url' => demonlist_list_url((string) $position, $activeList),
        ];
    }
}

foreach ($playersByKey as &$playerData) {
    foreach ((array) $playerData['demons_verified'] as $verifiedDemon) {
        $verifiedDemonId = isset($verifiedDemon['id']) ? (int) $verifiedDemon['id'] : 0;
        if ($verifiedDemonId < 1 || !isset($demonById[$verifiedDemonId])) {
            continue;
        }

        $verifiedInfo = $demonById[$verifiedDemonId];
        $verifiedPosition = (int) ($verifiedInfo['position'] ?? 0);
        if ($verifiedPosition < 1) {
            continue;
        }

        $verifiedName = trim((string) ($verifiedInfo['name'] ?? ($verifiedDemon['name'] ?? '')));
        if ($verifiedName === '') {
            continue;
        }

        $verifiedRequirement = (int) ($verifiedInfo['requirement'] ?? 100);
        $verifiedScore = pointercrate_score($verifiedPosition, $verifiedRequirement, 100);
        $updateHardest($playerData, $verifiedName, $verifiedPosition, $verifiedScore);
    }
}
unset($playerData);

$sortByDemonPosition = static function (array $items): array {
    $sorted = array_values($items);

    usort($sorted, static function (array $a, array $b): int {
        $aPos = isset($a['position']) ? (int) $a['position'] : PHP_INT_MAX;
        $bPos = isset($b['position']) ? (int) $b['position'] : PHP_INT_MAX;
        if ($aPos !== $bPos) {
            return $aPos <=> $bPos;
        }

        return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });

    return $sorted;
};

$players = array_values($playersByKey);
$userPointUpdates = [];

foreach ($players as &$player) {
    $player['completed'] = $sortByDemonPosition((array) $player['completed']);
    $player['main_completed'] = $sortByDemonPosition((array) $player['main_completed']);
    $player['extended_completed'] = $sortByDemonPosition((array) $player['extended_completed']);
    $player['legacy_completed'] = $sortByDemonPosition((array) $player['legacy_completed']);
    $player['demons_created'] = $sortByDemonPosition((array) $player['demons_created']);
    $player['demons_published'] = $sortByDemonPosition((array) $player['demons_published']);
    $player['demons_verified'] = $sortByDemonPosition((array) $player['demons_verified']);
    $player['progress_on'] = $sortByDemonPosition((array) $player['progress_on']);

    $verifierBonus = 0.0;
    foreach ((array) $player['demons_verified'] as $verifiedDemon) {
        $verifiedDemonId = isset($verifiedDemon['id']) ? (int) $verifiedDemon['id'] : 0;
        if ($verifiedDemonId < 1 || !isset($demonById[$verifiedDemonId])) {
            continue;
        }

        $verifiedInfo = $demonById[$verifiedDemonId];
        $verifiedLegacy = (int) ($verifiedInfo['legacy'] ?? 0) === 1;
        $verifiedPosition = (int) ($verifiedInfo['position'] ?? 0);
        $verifiedRequirement = (int) ($verifiedInfo['requirement'] ?? 100);

        if (!demonlist_is_ranked_entry($verifiedPosition, $verifiedLegacy)) {
            continue;
        }

        $fullVerifierScore = pointercrate_score($verifiedPosition, $verifiedRequirement, 100);
        $existingCompletionScore = (float) ($player['completion_scores'][$verifiedDemonId] ?? 0.0);

        // Award verifier full points for the level, without double-counting if they already completed it.
        if ($fullVerifierScore > $existingCompletionScore) {
            $verifierBonus += ($fullVerifierScore - $existingCompletionScore);
        }
    }

    $computedPoints = round((float) $player['score'] + $verifierBonus + (float) ($player['bonus_points'] ?? 0.0), 2);
    $player['points'] = $computedPoints;

    if ((bool) ($player['has_account'] ?? false) && $player['user_id'] !== null) {
        $storedPoints = round((float) ($player['stored_points'] ?? 0.0), 2);
        if (abs($storedPoints - $computedPoints) >= 0.01) {
            $userPointUpdates[] = [
                'id' => (int) $player['user_id'],
                'points' => $computedPoints,
            ];
        }
    }
}
unset($player);

if ($userPointUpdates !== []) {
    try {
        $updatePoints = db()->prepare('UPDATE users SET ' . $activePointsColumn . ' = :points WHERE id = :id');
        foreach ($userPointUpdates as $update) {
            $updatePoints->execute([
                ':points' => $update['points'],
                ':id' => $update['id'],
            ]);
        }
    } catch (Throwable) {
        // keep Stats Viewer available even if point sync fails
    }
}

usort($players, static function (array $a, array $b): int {
    $aBanned = !empty($a['is_banned']);
    $bBanned = !empty($b['is_banned']);
    if ($aBanned !== $bBanned) {
        return $aBanned ? 1 : -1;
    }

    $scoreCompare = (float) $b['points'] <=> (float) $a['points'];
    if ($scoreCompare !== 0) {
        return $scoreCompare;
    }

    $mainCompare = (int) $b['main_records'] <=> (int) $a['main_records'];
    if ($mainCompare !== 0) {
        return $mainCompare;
    }

    $recordsCompare = (int) $b['total_records'] <=> (int) $a['total_records'];
    if ($recordsCompare !== 0) {
        return $recordsCompare;
    }

    return strcasecmp((string) $a['username'], (string) $b['username']);
});

$rank = 0;
foreach ($players as &$player) {
    $playerBanned = !empty($player['is_banned']);
    if (!$playerBanned && (float) $player['points'] > 0.00001) {
        $rank++;
        $player['rank'] = $rank;
    } else {
        $player['rank'] = null;
    }
}
unset($player);

$playerBadgesByUser = user_badges_by_user_ids(
    $pdo,
    array_map(static fn(array $player): int => (int) ($player['user_id'] ?? 0), $players)
);
foreach ($players as &$player) {
    $userId = (int) ($player['user_id'] ?? 0);
    $player['badges'] = $userId > 0 ? ($playerBadgesByUser[$userId] ?? []) : [];
}
unset($player);

$countriesWithPlayers = [];
foreach ($players as $player) {
    $countryCode = normalize_country_code((string) ($player['country_code'] ?? ''));
    if ($countryCode === null) {
        continue;
    }

    $countriesWithPlayers[$countryCode] = country_name($countryCode) ?? $countryCode;
}
asort($countriesWithPlayers, SORT_NATURAL | SORT_FLAG_CASE);

$requestedUserId = (int) ($_GET['uid'] ?? 0);
$requestedKey = strtolower(trim((string) ($_GET['user'] ?? '')));
$view = strtolower(trim((string) ($_GET['view'] ?? 'players')));
if (!in_array($view, ['players', 'countries'], true)) {
    $view = 'players';
}

$requestedCountry = strtoupper(trim((string) ($_GET['country'] ?? '')));
if ($requestedCountry === 'WORLD') {
    $requestedCountry = '';
}
if ($requestedCountry !== '' && !isset($countriesWithPlayers[$requestedCountry])) {
    $requestedCountry = '';
}

$countryStats = [];
foreach ($players as $player) {
    $countryCode = normalize_country_code((string) ($player['country_code'] ?? ''));
    if ($countryCode === null || !empty($player['is_banned'])) {
        continue;
    }

    if (!isset($countryStats[$countryCode])) {
        $countryStats[$countryCode] = [
            'country_code' => $countryCode,
            'country_name' => country_name($countryCode) ?? $countryCode,
            'player_count' => 0,
            'total_points' => 0.0,
            'main_records' => 0,
            'extended_records' => 0,
            'legacy_records' => 0,
            'progress_records' => 0,
            'total_completions' => 0,
            'enjoyment_total' => 0,
            'enjoyment_count' => 0,
            'completed_demon_ids' => [],
            'created_count' => 0,
            'published_count' => 0,
            'verified_count' => 0,
            'members' => [],
            'best_player' => null,
            'best_points' => 0.0,
            'hardest_demon' => null,
            'hardest_position' => null,
            'hardest_score' => 0.0,
        ];
    }

    $points = (float) $player['points'];
    $countryStats[$countryCode]['player_count']++;
    $countryStats[$countryCode]['total_points'] += $points;
    $countryStats[$countryCode]['main_records'] += (int) $player['main_records'];
    $countryStats[$countryCode]['extended_records'] += (int) $player['extended_records'];
    $countryStats[$countryCode]['legacy_records'] += (int) $player['legacy_records'];
    $countryStats[$countryCode]['progress_records'] += (int) $player['total_progress_records'];
    $countryStats[$countryCode]['total_completions'] += (int) $player['total_completions'];
    $countryStats[$countryCode]['enjoyment_total'] += (int) $player['enjoyment_total'];
    $countryStats[$countryCode]['enjoyment_count'] += (int) $player['enjoyment_count'];
    $countryStats[$countryCode]['created_count'] += count((array) $player['demons_created']);
    $countryStats[$countryCode]['published_count'] += count((array) $player['demons_published']);
    $countryStats[$countryCode]['verified_count'] += count((array) $player['demons_verified']);

    foreach ((array) $player['completed'] as $completedDemon) {
        $completedDemonId = (int) ($completedDemon['id'] ?? 0);
        if ($completedDemonId > 0) {
            $countryStats[$countryCode]['completed_demon_ids'][$completedDemonId] = true;
        }
    }
    $memberUserId = (int) ($player['user_id'] ?? 0);
    $memberProfileUrl = $memberUserId > 0
        ? base_url('players.php?uid=' . $memberUserId)
        : base_url('players.php?user=' . rawurlencode((string) $player['username']));
    $countryStats[$countryCode]['members'][] = [
        'display_name' => (string) ($player['display_name'] ?? $player['username']),
        'profile_url' => $memberProfileUrl,
        'global_rank' => $player['rank'] !== null ? (int) $player['rank'] : null,
        'points' => $points,
        'completions' => (int) $player['total_completions'],
        'progress_records' => (int) $player['total_progress_records'],
        'hardest_demon' => $player['hardest_demon'] !== null ? (string) $player['hardest_demon'] : null,
        'hardest_position' => $player['hardest_position'] !== null ? (int) $player['hardest_position'] : null,
    ];

    if ($points > $countryStats[$countryCode]['best_points']) {
        $countryStats[$countryCode]['best_points'] = $points;
        $countryStats[$countryCode]['best_player'] = (string) ($player['display_name'] ?? $player['username']);
    }

    if ($player['hardest_demon'] !== null) {
        $hardestScore = (float) $player['hardest_score'];
        $hardestPosition = $player['hardest_position'] !== null ? (int) $player['hardest_position'] : null;
        $currentHardestScore = $countryStats[$countryCode]['hardest_score'];
        $currentHardestPosition = $countryStats[$countryCode]['hardest_position'];

        $isBetter = $hardestScore > $currentHardestScore;
        if (!$isBetter && abs($hardestScore - $currentHardestScore) < 0.00001) {
            $isBetter = $currentHardestPosition === null || ($hardestPosition !== null && $hardestPosition < $currentHardestPosition);
        }

        if ($isBetter) {
            $countryStats[$countryCode]['hardest_score'] = $hardestScore;
            $countryStats[$countryCode]['hardest_position'] = $hardestPosition;
            $countryStats[$countryCode]['hardest_demon'] = (string) $player['hardest_demon'];
        }
    }
}

$countryStatsList = array_values($countryStats);
usort($countryStatsList, static function (array $a, array $b): int {
    if (abs($a['total_points'] - $b['total_points']) > 0.00001) {
        return $b['total_points'] <=> $a['total_points'];
    }

    return $a['country_name'] <=> $b['country_name'];
});

$countryRankCounter = 0;
foreach ($countryStatsList as &$countryEntry) {
    if ($countryEntry['total_points'] > 0.00001) {
        $countryRankCounter++;
        $countryEntry['rank'] = $countryRankCounter;
    } else {
        $countryEntry['rank'] = null;
    }

    usort($countryEntry['members'], static function (array $a, array $b): int {
        $pointsCompare = (float) $b['points'] <=> (float) $a['points'];
        if ($pointsCompare !== 0) {
            return $pointsCompare;
        }

        $completionCompare = (int) $b['completions'] <=> (int) $a['completions'];
        if ($completionCompare !== 0) {
            return $completionCompare;
        }

        return strcasecmp((string) $a['display_name'], (string) $b['display_name']);
    });
    foreach ($countryEntry['members'] as $memberIndex => &$countryMember) {
        $countryMember['country_rank'] = $memberIndex + 1;
    }
    unset($countryMember);

    $bestMember = $countryEntry['members'][0] ?? null;
    if (is_array($bestMember)) {
        $countryEntry['best_player'] = (string) $bestMember['display_name'];
        $countryEntry['best_points'] = (float) $bestMember['points'];
    }

    $countryEntry['average_points'] = $countryEntry['player_count'] > 0
        ? (float) $countryEntry['total_points'] / (int) $countryEntry['player_count']
        : 0.0;
    $countryRecordCount = (int) $countryEntry['total_completions'] + (int) $countryEntry['progress_records'];
    $countryEntry['completion_rate'] = $countryRecordCount > 0
        ? ((int) $countryEntry['total_completions'] / $countryRecordCount) * 100
        : 0.0;
    $countryEntry['average_enjoyment'] = $countryEntry['enjoyment_count'] > 0
        ? (float) $countryEntry['enjoyment_total'] / (int) $countryEntry['enjoyment_count']
        : null;
    $countryEntry['unique_completions'] = count($countryEntry['completed_demon_ids']);
    unset($countryEntry['completed_demon_ids']);
}
unset($countryEntry);

$selectedCountryIndex = 0;
if ($requestedCountry !== '') {
    foreach ($countryStatsList as $index => $countryEntry) {
        if ($countryEntry['country_code'] === $requestedCountry) {
            $selectedCountryIndex = $index;
            break;
        }
    }
}
$selectedCountry = $countryStatsList[$selectedCountryIndex] ?? null;
$countryMapData = [];
foreach ($countryStatsList as $countryEntry) {
    $countryCode = normalize_country_code((string) ($countryEntry['country_code'] ?? ''));
    if ($countryCode === null) {
        continue;
    }

    $countryMapData[$countryCode] = [
        'name' => (string) $countryEntry['country_name'],
        'rank' => $countryEntry['rank'] !== null ? (int) $countryEntry['rank'] : null,
        'points' => (float) $countryEntry['total_points'],
        'players' => (int) $countryEntry['player_count'],
        'url' => demonlist_list_url(
            'players.php?view=countries&country=' . rawurlencode($countryCode),
            $activeList
        ),
    ];
}

$selectedIndex = -1;

if ($players !== []) {
    if ($requestedUserId > 0) {
        foreach ($players as $index => $player) {
            if ((int) ($player['user_id'] ?? 0) === $requestedUserId) {
                $selectedIndex = $index;
                break;
            }
        }
    } elseif ($requestedKey !== '') {
        foreach ($players as $index => $player) {
            if ((string) $player['key'] === $requestedKey) {
                $selectedIndex = $index;
                break;
            }
        }
    }
}

$hasSelectedPlayer = $selectedIndex >= 0 && isset($players[$selectedIndex]);
$selectedPlayer = $players[$selectedIndex] ?? ($players[0] ?? null);

$serializeDemonItems = static function (array $items, bool $useLabel = false): array {
    $result = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }

        $name = trim((string) ($item['name'] ?? ''));
        if ($name === '') {
            continue;
        }

        $result[] = [
            'name' => $name,
            'position' => isset($item['position']) ? (int) $item['position'] : null,
            'is_main' => !empty($item['is_main']),
            'is_ratedplus_only' => !empty($item['is_ratedplus_only']),
            'url' => trim((string) ($item['url'] ?? '')),
            'label' => $useLabel ? trim((string) ($item['label'] ?? $name)) : null,
        ];
    }

    return $result;
};

$playersPayload = [];
foreach ($players as $player) {
    $countryCode = normalize_country_code((string) ($player['country_code'] ?? ''));
    $hardestLabel = t('common.none');
    if ($player['hardest_demon'] !== null) {
        $hardestLabel = $player['hardest_position'] !== null
            ? ('#' . (int) $player['hardest_position'] . ' ' . (string) $player['hardest_demon'])
            : (string) $player['hardest_demon'];
    }

    $points = round((float) $player['points'], 2);
    $badgePayload = user_badges_payload((array) ($player['badges'] ?? []));
    $badgeSearch = implode(' ', array_map(static fn(array $badge): string => (string) ($badge['name'] ?? ''), $badgePayload));
    $playersPayload[] = [
        'key' => (string) $player['key'],
        'user_id' => $player['user_id'] !== null ? (int) $player['user_id'] : null,
        'username' => (string) $player['username'],
        'display_name' => (string) ($player['display_name'] ?? $player['username']),
        'country_code' => $countryCode ?? '',
        'rank' => $player['rank'] !== null ? (int) $player['rank'] : null,
        'points' => $points,
        'total_records' => (int) $player['total_records'],
        'total_progress_records' => (int) $player['total_progress_records'],
        'total_completions' => (int) $player['total_completions'],
        'main_records' => (int) $player['main_records'],
        'extended_records' => (int) $player['extended_records'],
        'legacy_records' => (int) $player['legacy_records'],
        'created_count' => count((array) $player['demons_created']),
        'published_count' => count((array) $player['demons_published']),
        'verified_count' => count((array) $player['demons_verified']),
        'hardest_demon' => $player['hardest_demon'] !== null ? (string) $player['hardest_demon'] : t('common.none'),
        'hardest_position' => $player['hardest_position'] !== null ? (int) $player['hardest_position'] : null,
        'hardest_label' => $hardestLabel,
        'completed' => $serializeDemonItems((array) $player['completed']),
        'main_completed' => $serializeDemonItems((array) $player['main_completed']),
        'extended_completed' => $serializeDemonItems((array) $player['extended_completed']),
        'legacy_completed' => $serializeDemonItems((array) $player['legacy_completed']),
        'demons_created' => $serializeDemonItems((array) $player['demons_created']),
        'demons_published' => $serializeDemonItems((array) $player['demons_published']),
        'demons_verified' => $serializeDemonItems((array) $player['demons_verified']),
        'progress_on' => $serializeDemonItems((array) $player['progress_on'], true),
        'badges' => $badgePayload,
        'flag_url' => country_flag_asset_url($countryCode),
        'search' => strtolower((string) ($player['display_name'] ?? $player['username'])) . ' '
            . strtolower((string) $player['username']) . ' '
            . (($player['rank'] !== null) ? ('#' . (int) $player['rank']) : '') . ' '
            . number_format($points, 2) . ' '
            . (int) $player['total_completions'] . ' '
            . strtolower($badgeSearch),
    ];
}

$isSpecificPlayerProfile = $view === 'players'
    && $selectedPlayer !== null
    && (($requestedUserId > 0 && (int) ($selectedPlayer['user_id'] ?? 0) === $requestedUserId)
        || ($requestedKey !== '' && (string) ($selectedPlayer['key'] ?? '') === $requestedKey));
$playerPageMeta = [];
if ($isSpecificPlayerProfile && $selectedPlayer !== null) {
    $playerUserId = (int) ($selectedPlayer['user_id'] ?? 0);
    $playerPath = $playerUserId > 0
        ? 'players.php?uid=' . $playerUserId
        : 'players.php?user=' . rawurlencode((string) $selectedPlayer['username']);
    $playerProfileUrl = absolute_url(demonlist_list_url($playerPath, $activeList));
    $playerDisplayName = trim((string) ($selectedPlayer['display_name'] ?? $selectedPlayer['username']));
    $playerUsername = trim((string) ($selectedPlayer['username'] ?? ''));
    $playerCountryCode = normalize_country_code((string) ($selectedPlayer['country_code'] ?? ''));
    $playerFlagEmoji = country_flag_emoji($playerCountryCode);
    $playerRankText = $selectedPlayer['rank'] !== null ? '#' . (int) $selectedPlayer['rank'] : t('common.none');
    $playerHardestText = t('common.none');
    if (($selectedPlayer['hardest_demon'] ?? null) !== null) {
        $playerHardestText = ($selectedPlayer['hardest_position'] !== null
            ? '#' . (int) $selectedPlayer['hardest_position'] . ' '
            : '') . (string) $selectedPlayer['hardest_demon'];
    }

    $playerHeading = '-# ' . app_name() . ' · PLAYER RANKING'
        . "\n# **" . $playerRankText . ' - '
        . ($playerFlagEmoji !== '' ? $playerFlagEmoji . ' ' : '')
        . $playerDisplayName . '**';
    $playerEmbedComponents = [
        ['type' => 10, 'content' => $playerHeading],
        ['type' => 14, 'divider' => true, 'spacing' => 2],
    ];

    $playerInfoLines = [
        '**' . number_format((float) $selectedPlayer['points'], 2) . ' points**  ·  ' . (int) $selectedPlayer['total_completions'] . ' completions  ·  ' . (int) $selectedPlayer['total_progress_records'] . ' progress',
        "**Hardest level**\n" . $playerHardestText,
    ];
    $playerEmbedComponents[] = ['type' => 10, 'content' => implode("\n\n", $playerInfoLines)];
    $playerEmbedComponents[] = ['type' => 14, 'divider' => true, 'spacing' => 2];
    $playerEmbedComponents[] = ['type' => 10, 'content' => "**List placements**\n" . t('list.main') . ' ' . (int) $selectedPlayer['main_records']
            . ' · ' . t('list.extended') . ' ' . (int) $selectedPlayer['extended_records']
            . ' · ' . t('list.legacy') . ' ' . (int) $selectedPlayer['legacy_records']];
    $playerEmbedComponents[] = ['type' => 10, 'content' => "**Community contributions**\n" . count((array) $selectedPlayer['demons_created']) . ' created'
            . ' · ' . count((array) $selectedPlayer['demons_published']) . ' published'
            . ' · ' . count((array) $selectedPlayer['demons_verified']) . ' verified'];
    $playerEmbedComponents[] = ['type' => 14, 'spacing' => 2];
    $playerEmbedComponents[] = ['type' => 1, 'components' => [
        [
            'type' => 2,
            'style' => 5,
            'label' => 'Open Player',
            'url' => $playerProfileUrl,
        ],
        [
            'type' => 2,
            'style' => 5,
            'label' => 'Player Rankings',
            'url' => absolute_url(demonlist_list_url('players.php', $activeList)),
        ],
    ]];

    $playerSocialDescription = $playerRankText . ' · ' . number_format((float) $selectedPlayer['points'], 2) . ' points'
        . ' · Hardest: ' . $playerHardestText
        . ' · ' . (int) $selectedPlayer['total_completions'] . ' completions';
    $playerPageMeta = [
        'title' => $playerDisplayName . ' · Player',
        'description' => $playerSocialDescription,
        'social_description' => $playerSocialDescription,
        'url' => demonlist_list_url($playerPath, $activeList),
        'type' => 'article',
        'discord_component_embed' => [
            'component' => [
                'type' => 17,
                'accent_color' => 9127158,
                'components' => $playerEmbedComponents,
            ],
        ],
    ];
}

render_header(
    $isSpecificPlayerProfile && $selectedPlayer !== null
        ? (string) ($selectedPlayer['display_name'] ?? $selectedPlayer['username'])
        : t('stats.title'),
    'players',
    $playerPageMeta
);
?>
<section class="panel <?= $countryMapData === [] ? 'fade' : '' ?> stats-viewer-panel stats-viewer-panel-<?= e($view) ?> stats-viewer-list-<?= e($activeList) ?><?= $countryMapData !== [] ? ' stats-viewer-panel-has-map' : '' ?>">
    <div class="panel-head">
        <h1><?= e(t('stats.title')) ?></h1>
        <p><?= e(t('stats.intro')) ?></p>
        <?php if ($activeList === 'ratedplus'): ?>
            <p class="ratedplus-stats-context"><span><?= e(t('list.ratedplus_badge')) ?></span> <?= e(t('list.ratedplus_stats_context', ['list' => t('list.ratedplus')])) ?></p>
        <?php endif; ?>
    </div>

    <nav class="stats-viewer-tabs" aria-label="<?= e(t('stats.title')) ?>">
        <a
            class="button white hover<?= $view === 'players' ? ' active' : '' ?>"
            href="<?= e(demonlist_list_url('players.php?view=players', $activeList)) ?>"
            <?= $view === 'players' ? 'aria-current="page"' : '' ?>
        ><?= e(t('stats.players_tab')) ?></a>
        <a
            class="button white hover<?= $view === 'countries' ? ' active' : '' ?>"
            href="<?= e(demonlist_list_url('players.php?view=countries', $activeList)) ?>"
            <?= $view === 'countries' ? 'aria-current="page"' : '' ?>
        ><?= e(t('stats.countries_tab')) ?></a>
    </nav>

    <?php if ($countryMapData !== []): ?>
        <?php require dirname(__DIR__) . '/includes/stats_country_map.php'; ?>
    <?php endif; ?>

    <div class="stats-viewer-layout">
        <div class="stats-viewer-main">
    <?php if ($view === 'countries'): ?>
        <header class="stats-viewer-main-heading">
            <h2><?= e(t('stats.title')) ?> - <?= e(t('stats.countries_tab')) ?></h2>
        </header>
        <?php if ($countryStatsList === [] || $selectedCountry === null): ?>
            <p class="muted"><?= e(t('stats.no_country')) ?></p>
        <?php else: ?>
            <?php
            $countryHardestLabel = t('common.none');
            if ($selectedCountry['hardest_demon'] !== null) {
                $countryHardestLabel = $selectedCountry['hardest_position'] !== null
                    ? ('#' . (int) $selectedCountry['hardest_position'] . ' ' . (string) $selectedCountry['hardest_demon'])
                    : (string) $selectedCountry['hardest_demon'];
            }
            ?>
            <div class="stats-viewer-grid">
                <aside class="stats-viewer-sidebar">
                    <label class="stats-viewer-search stats-country-search" for="stats-country-search">
                        <i class="fa fa-search" aria-hidden="true"></i>
                        <input id="stats-country-search" type="text" placeholder="<?= e(t('stats.search_countries')) ?>" autocomplete="off">
                        <button id="stats-country-search-clear" type="button" aria-label="<?= e(t('stats.clear_search')) ?>">&times;</button>
                    </label>
                    <ul class="stats-player-list">
                        <?php foreach ($countryStatsList as $index => $countryEntry): ?>
                            <?php $countryRankLabel = $countryEntry['rank'] !== null ? '#' . (int) $countryEntry['rank'] : '-'; ?>
                            <li class="stats-player-item <?= $index === $selectedCountryIndex ? 'active' : '' ?>" data-country-search="<?= e(strtolower((string) $countryEntry['country_name'] . ' ' . (string) $countryEntry['country_code'])) ?>">
                                <a class="stats-player-button" data-country-code="<?= e((string) $countryEntry['country_code']) ?>" href="<?= e(demonlist_list_url('players.php?view=countries&country=' . rawurlencode((string) $countryEntry['country_code']), $activeList)) ?>">
                                    <span class="stats-player-rank"><?= e($countryRankLabel) ?></span>
                                    <span class="stats-player-name"><?= country_flag_html((string) $countryEntry['country_code'], true) ?><span><?= e((string) $countryEntry['country_name']) ?></span></span>
                                    <span class="stats-player-score"><?= e(number_format((float) $countryEntry['total_points'], 2)) ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </aside>

                <section class="stats-viewer-detail">
                    <div class="stats-viewer-player-head">
                        <h2 class="stats-viewer-player-title">
                            <span><?= country_flag_html((string) $selectedCountry['country_code'], true) ?></span>
                            <span class="stats-viewer-player-name"><?= e((string) $selectedCountry['country_name']) ?></span>
                        </h2>
                    </div>

                    <div class="stats-viewer-summary">
                        <article class="stats-viewer-summary-card">
                            <h3><?= e(t('stats.nation_rank')) ?></h3>
                            <p><?= $selectedCountry['rank'] !== null ? '#' . (int) $selectedCountry['rank'] : '-' ?></p>
                        </article>
                        <article class="stats-viewer-summary-card">
                            <h3><?= e(t('stats.total_points')) ?></h3>
                            <p><?= e(number_format((float) $selectedCountry['total_points'], 2)) ?></p>
                        </article>
                        <article class="stats-viewer-summary-card">
                            <h3><?= e(t('stats.players')) ?></h3>
                            <p><?= (int) $selectedCountry['player_count'] ?></p>
                        </article>
                        <article class="stats-viewer-summary-card stats-viewer-summary-card-best">
                            <h3><?= e(t('stats.best_player')) ?></h3>
                            <p><?= $selectedCountry['best_player'] !== null ? e((string) $selectedCountry['best_player']) : e(t('common.none')) ?></p>
                        </article>
                        <article class="stats-viewer-summary-card stats-viewer-summary-card-contrib">
                            <h3><?= e(t('stats.hardest_demon')) ?></h3>
                            <p><?= e($countryHardestLabel) ?></p>
                        </article>
                        <article class="stats-viewer-summary-card stats-viewer-summary-card-breakdown">
                            <h3><?= e(t('stats.demonlist_stats')) ?></h3>
                            <p><?= e(t('stats.breakdown', ['main' => (int) $selectedCountry['main_records'], 'extended' => (int) $selectedCountry['extended_records'], 'legacy' => (int) $selectedCountry['legacy_records'], 'progress' => (int) $selectedCountry['progress_records']])) ?></p>
                        </article>
                    </div>

                    <section class="country-advanced-stats" aria-labelledby="country-advanced-title">
                        <h3 id="country-advanced-title" class="country-stats-section-title"><?= e(t('stats.advanced_country_stats')) ?></h3>
                        <div class="country-metric-grid">
                            <article class="country-metric">
                                <span><?= e(t('stats.total_completions')) ?></span>
                                <strong><?= e(number_format((int) $selectedCountry['total_completions'])) ?></strong>
                            </article>
                            <article class="country-metric">
                                <span><?= e(t('stats.unique_completions')) ?></span>
                                <strong><?= e(number_format((int) $selectedCountry['unique_completions'])) ?></strong>
                            </article>
                            <article class="country-metric">
                                <span><?= e(t('stats.progress_records')) ?></span>
                                <strong><?= e(number_format((int) $selectedCountry['progress_records'])) ?></strong>
                            </article>
                            <article class="country-metric">
                                <span><?= e(t('stats.completion_rate')) ?></span>
                                <strong><?= e(number_format((float) $selectedCountry['completion_rate'], 1)) ?>%</strong>
                            </article>
                            <article class="country-metric">
                                <span><?= e(t('stats.average_points')) ?></span>
                                <strong><?= e(number_format((float) $selectedCountry['average_points'], 2)) ?></strong>
                            </article>
                            <article class="country-metric">
                                <span><?= e(t('stats.average_enjoyment')) ?></span>
                                <strong><?= $selectedCountry['average_enjoyment'] !== null ? e(number_format((float) $selectedCountry['average_enjoyment'], 2)) . '/10' : '-' ?></strong>
                            </article>
                        </div>
                        <p class="country-contribution-summary">
                            <strong><?= e(t('stats.contributions')) ?>:</strong>
                            <?= e(t('stats.contrib_counts', [
                                'created' => (int) $selectedCountry['created_count'],
                                'published' => (int) $selectedCountry['published_count'],
                                'verified' => (int) $selectedCountry['verified_count'],
                            ])) ?>
                        </p>
                    </section>

                    <section class="country-member-ranking" aria-labelledby="country-ranking-title">
                        <h3 id="country-ranking-title" class="country-stats-section-title"><?= e(t('stats.country_player_ranking')) ?></h3>
                        <ol class="country-member-list">
                            <?php foreach ((array) $selectedCountry['members'] as $countryMember): ?>
                                <?php
                                $memberHardest = t('common.none');
                                if ($countryMember['hardest_demon'] !== null) {
                                    $memberHardest = $countryMember['hardest_position'] !== null
                                        ? ('#' . (int) $countryMember['hardest_position'] . ' ' . (string) $countryMember['hardest_demon'])
                                        : (string) $countryMember['hardest_demon'];
                                }
                                ?>
                                <li class="country-member-item">
                                    <span class="country-member-rank">#<?= (int) $countryMember['country_rank'] ?></span>
                                    <a class="country-member-identity" href="<?= e((string) $countryMember['profile_url']) ?>">
                                        <strong><?= e((string) $countryMember['display_name']) ?></strong>
                                        <span><?= e(t('stats.global_rank')) ?> <?= $countryMember['global_rank'] !== null ? '#' . (int) $countryMember['global_rank'] : '-' ?></span>
                                    </a>
                                    <dl class="country-member-metrics">
                                        <div>
                                            <dt><?= e(t('common.points')) ?></dt>
                                            <dd><?= e(number_format((float) $countryMember['points'], 2)) ?></dd>
                                        </div>
                                        <div>
                                            <dt><?= e(t('stats.completed')) ?></dt>
                                            <dd><?= (int) $countryMember['completions'] ?></dd>
                                        </div>
                                        <div>
                                            <dt><?= e(t('stats.hardest_demon')) ?></dt>
                                            <dd><?= e($memberHardest) ?></dd>
                                        </div>
                                    </dl>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </section>
                </section>
            </div>
        <?php endif; ?>
    <?php elseif ($players === []): ?>
        <header class="stats-viewer-main-heading">
            <h2><?= e(t('stats.title')) ?> - <?= e(t('stats.international')) ?></h2>
        </header>
        <p class="muted"><?= e(t('stats.no_player')) ?></p>
    <?php else: ?>
        <?php
        $selectedCountryCode = normalize_country_code((string) ($selectedPlayer['country_code'] ?? ''));
        $selectedFlag = country_flag_html($selectedCountryCode, true);
        $selectedHardestLabel = t('common.none');
        if (($selectedPlayer['hardest_demon'] ?? null) !== null) {
            $selectedHardestLabel = $selectedPlayer['hardest_position'] !== null
                ? ('#' . (int) $selectedPlayer['hardest_position'] . ' ' . (string) $selectedPlayer['hardest_demon'])
                : (string) $selectedPlayer['hardest_demon'];
        }
        ?>
        <header class="stats-viewer-main-heading">
            <h2>
                <span><?= e(t('stats.title')) ?> -</span>
                <label class="stats-viewer-country" for="stats-country-filter">
                    <span class="sr-only"><?= e(t('stats.international')) ?></span>
                    <select id="stats-country-filter">
                        <option value="" <?= $requestedCountry === '' ? 'selected' : '' ?>><?= e(t('stats.international')) ?></option>
                        <?php foreach ($countriesWithPlayers as $countryCode => $countryName): ?>
                            <option value="<?= e($countryCode) ?>" <?= $requestedCountry === $countryCode ? 'selected' : '' ?>><?= e($countryName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </h2>
        </header>
        <div class="stats-viewer-grid">
            <aside class="stats-viewer-sidebar">
                <label class="stats-viewer-search" for="stats-player-search">
                    <i class="fa fa-search" aria-hidden="true"></i>
                    <input id="stats-player-search" type="text" placeholder="<?= e(t('stats.search_placeholder')) ?>" autocomplete="off">
                    <button id="stats-player-search-clear" type="button" aria-label="<?= e(t('stats.clear_search')) ?>">&times;</button>
                </label>

                <ul id="stats-player-list" class="stats-player-list">
                    <?php foreach ($players as $index => $player): ?>
                        <?php
                        $countryCode = normalize_country_code((string) ($player['country_code'] ?? ''));
                        $countryFlag = country_flag_html($countryCode, true);
                        $rankLabel = $player['rank'] !== null ? '#' . (int) $player['rank'] : '-';
                        ?>
                        <li
                            class="stats-player-item <?= $index === $selectedIndex ? 'active' : '' ?>"
                            data-player-key="<?= e((string) $player['key']) ?>"
                            data-country-code="<?= e((string) ($countryCode ?? '')) ?>"
                            data-search-value="<?= e(strtolower((string) ($player['display_name'] ?? $player['username'])) . ' ' . strtolower((string) $player['username']) . ' ' . strtolower($rankLabel)) ?>"
                        >
                            <button type="button" class="stats-player-button" data-player-select="<?= e((string) $player['key']) ?>">
                                <span class="stats-player-rank"><?= e($rankLabel) ?></span>
                                <span class="stats-player-name"><?= $countryFlag ?><span><?= e((string) ($player['display_name'] ?? $player['username'])) ?></span></span>
                                <span class="stats-player-score"><?= e(number_format((float) $player['points'], 2)) ?></span>
                            </button>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <div class="stats-viewer-pagination">
                    <button id="stats-viewer-prev" type="button" class="button white hover small"><?= e(t('stats.previous')) ?></button>
                    <button id="stats-viewer-next" type="button" class="button white hover small"><?= e(t('stats.next')) ?></button>
                </div>
            </aside>

            <section class="stats-viewer-detail" id="stats-viewer-detail">
                <p class="stats-viewer-welcome" id="stats-viewer-welcome" <?= $hasSelectedPlayer ? 'hidden' : '' ?>><?= e(t('stats.viewer_welcome')) ?></p>
                <div id="stats-viewer-selected-content" <?= $hasSelectedPlayer ? '' : 'hidden' ?>>
                <div class="stats-viewer-player-head">
                    <h2 class="stats-viewer-player-title">
                        <span id="stats-player-flag"><?= $selectedFlag ?></span>
                        <span id="stats-player-name" class="stats-viewer-player-name"><?= e((string) ($selectedPlayer['display_name'] ?? $selectedPlayer['username'])) ?></span>
                        <span id="stats-player-badges" class="stats-viewer-badges"><?= render_user_badges((array) ($selectedPlayer['badges'] ?? []), 'stats-viewer-badge-list') ?></span>
                    </h2>
                </div>

                <div class="stats-viewer-summary">
                    <article class="stats-viewer-summary-card">
                        <h3><?= e(t('stats.demonlist_rank')) ?></h3>
                        <p id="stats-rank"><?= $selectedPlayer['rank'] !== null ? '#' . (int) $selectedPlayer['rank'] : '-' ?></p>
                    </article>
                    <article class="stats-viewer-summary-card">
                        <h3><?= e(t('stats.total_points')) ?></h3>
                        <p id="stats-score"><?= e(number_format((float) $selectedPlayer['points'], 2)) ?></p>
                    </article>
                    <article class="stats-viewer-summary-card">
                        <h3><?= e(t('stats.hardest_demon')) ?></h3>
                        <p id="stats-hardest"><?= e($selectedHardestLabel) ?></p>
                    </article>
                    <article class="stats-viewer-summary-card stats-viewer-summary-card-contrib">
                        <h3><?= e(t('stats.contributions')) ?></h3>
                        <p id="stats-contrib"><?= e(t('stats.contrib_counts', ['created' => count((array) $selectedPlayer['demons_created']), 'published' => count((array) $selectedPlayer['demons_published']), 'verified' => count((array) $selectedPlayer['demons_verified'])])) ?></p>
                    </article>
                    <article class="stats-viewer-summary-card stats-viewer-summary-card-breakdown">
                        <h3><?= e(t('stats.demonlist_stats')) ?></h3>
                        <p id="stats-breakdown"><?= e(t('stats.breakdown', ['main' => (int) $selectedPlayer['main_records'], 'extended' => (int) $selectedPlayer['extended_records'], 'legacy' => (int) $selectedPlayer['legacy_records'], 'progress' => (int) $selectedPlayer['total_progress_records']])) ?></p>
                    </article>
                </div>

                <div class="stats-viewer-lines">
                    <article>
                        <h3><?= e(t('stats.main_completed')) ?></h3>
                        <p id="stats-main-completed"><?= render_stats_demon_links((array) $selectedPlayer['main_completed']) ?></p>
                    </article>
                    <article>
                        <h3><?= e(t('stats.extended_completed')) ?></h3>
                        <p id="stats-extended-completed"><?= render_stats_demon_links((array) $selectedPlayer['extended_completed']) ?></p>
                    </article>
                    <article>
                        <h3><?= e(t('stats.legacy_completed')) ?></h3>
                        <p id="stats-legacy-completed"><?= render_stats_demon_links((array) $selectedPlayer['legacy_completed']) ?></p>
                    </article>
                    <article>
                        <h3><?= e(t('stats.created')) ?></h3>
                        <p id="stats-created"><?= render_stats_demon_links((array) $selectedPlayer['demons_created']) ?></p>
                    </article>
                    <article>
                        <h3><?= e(t('stats.published')) ?></h3>
                        <p id="stats-published"><?= render_stats_demon_links((array) $selectedPlayer['demons_published']) ?></p>
                    </article>
                    <article>
                        <h3><?= e(t('stats.verified')) ?></h3>
                        <p id="stats-verified"><?= render_stats_demon_links((array) $selectedPlayer['demons_verified']) ?></p>
                    </article>
                    <article>
                        <h3><?= e(t('stats.progress_on')) ?></h3>
                        <p id="stats-progress"><?= render_stats_demon_links((array) $selectedPlayer['progress_on'], true) ?></p>
                    </article>
                </div>
                </div>
            </section>
        </div>

        <script nonce="<?= e((string) ($GLOBALS['app_csp_nonce'] ?? '')) ?>">
        (() => {
            const data = <?= json_encode($playersPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const statsText = <?= json_encode([
                'none' => t('common.none'),
                'breakdown' => t('stats.breakdown'),
                'contrib' => t('stats.contrib_counts'),
                'players' => t('stats.players'),
                'international' => t('stats.international'),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const statsTr = (template, replace = {}) => {
                let text = String(template || '');
                Object.entries(replace).forEach(([name, value]) => {
                    text = text.replaceAll(`{${name}}`, String(value));
                });
                return text;
            };
            if (!Array.isArray(data) || data.length === 0) {
                return;
            }

            const list = document.getElementById('stats-player-list');
            const countryFilter = document.getElementById('stats-country-filter');
            const searchInput = document.getElementById('stats-player-search');
            const clearSearch = document.getElementById('stats-player-search-clear');
            const prevButton = document.getElementById('stats-viewer-prev');
            const nextButton = document.getElementById('stats-viewer-next');
            const detailEl = document.getElementById('stats-viewer-detail');
            const welcomeEl = document.getElementById('stats-viewer-welcome');
            const selectedContentEl = document.getElementById('stats-viewer-selected-content');

            const flagEl = document.getElementById('stats-player-flag');
            const nameEl = document.getElementById('stats-player-name');
            const badgesEl = document.getElementById('stats-player-badges');
            const rankEl = document.getElementById('stats-rank');
            const scoreEl = document.getElementById('stats-score');
            const breakdownEl = document.getElementById('stats-breakdown');
            const hardestEl = document.getElementById('stats-hardest');
            const contribEl = document.getElementById('stats-contrib');
            const mainCompletedEl = document.getElementById('stats-main-completed');
            const extendedCompletedEl = document.getElementById('stats-extended-completed');
            const legacyCompletedEl = document.getElementById('stats-legacy-completed');
            const createdEl = document.getElementById('stats-created');
            const publishedEl = document.getElementById('stats-published');
            const verifiedEl = document.getElementById('stats-verified');
            const progressEl = document.getElementById('stats-progress');

            if (!(list instanceof HTMLElement) || !(searchInput instanceof HTMLInputElement)) {
                return;
            }

            const items = Array.from(list.querySelectorAll('.stats-player-item'));
            const indexByKey = new Map();
            data.forEach((player, index) => {
                indexByKey.set(player.key, index);
            });

            let currentIndex = <?= (int) $selectedIndex ?>;
            let visibleIndexes = data.map((_, index) => index);
            let demonSortMode = 'alphabetical';

            const renderDemonList = (target, demons, useLabel = false) => {
                if (!(target instanceof HTMLElement)) {
                    return;
                }

                target.textContent = '';
                if (!Array.isArray(demons) || demons.length === 0) {
                    target.textContent = statsText.none;
                    return;
                }

                const orderedDemons = demons
                    .filter((demon) => String(demon?.name || '').trim() !== '')
                    .slice();
                if (!useLabel) {
                    orderedDemons.sort((first, second) => {
                        if (demonSortMode === 'position') {
                            const firstPosition = first?.position !== null && Number.isFinite(Number(first?.position))
                                ? Number(first.position)
                                : Number.POSITIVE_INFINITY;
                            const secondPosition = second?.position !== null && Number.isFinite(Number(second?.position))
                                ? Number(second.position)
                                : Number.POSITIVE_INFINITY;
                            return firstPosition - secondPosition;
                        }
                        return String(first?.name || '').localeCompare(String(second?.name || ''), undefined, {
                            numeric: true,
                            sensitivity: 'base',
                        });
                    });
                }

                orderedDemons.forEach((demon, index) => {
                    const position = Number.isFinite(Number(demon?.position)) ? Number(demon.position) : null;
                    const demonName = String(demon?.name || '').trim();

                    let label = demonName;
                    if (useLabel) {
                        label = String(demon?.label || demonName).trim();
                    } else if (position !== null && position > 0) {
                        label = `#${position} ${demonName}`;
                    }

                    const url = typeof demon?.url === 'string' ? demon.url : '';
                    if (url !== '') {
                        const link = document.createElement('a');
                        link.className = `link stats-demon-link${demon?.is_main ? ' stats-demon-link-main' : ''}${demon?.is_ratedplus_only ? ' ratedplus-only-link' : ''}`;
                        link.href = url;
                        link.textContent = label;
                        target.appendChild(link);
                    } else if (demon?.is_main) {
                        const span = document.createElement('span');
                        span.className = 'stats-demon-link-main';
                        span.textContent = label;
                        target.appendChild(span);
                    } else {
                        target.appendChild(document.createTextNode(label));
                    }

                    if (index < orderedDemons.length - 1) {
                        target.appendChild(document.createTextNode(' - '));
                    }
                });

                if (target.textContent === '') {
                    target.textContent = statsText.none;
                }
            };

            const setActiveItem = (key) => {
                items.forEach((item) => {
                    const itemKey = item.getAttribute('data-player-key');
                    item.classList.toggle('active', itemKey === key);
                });
            };

            const renderFlag = (flagUrl) => {
                if (!(flagEl instanceof HTMLElement)) {
                    return;
                }

                flagEl.innerHTML = '';
                if (typeof flagUrl !== 'string' || flagUrl === '') {
                    return;
                }

                const flag = document.createElement('span');
                flag.className = 'flag-icon';
                flag.style.backgroundImage = `url('${flagUrl.replace(/'/g, "%27")}')`;
                flag.style.marginRight = '6px';
                flagEl.appendChild(flag);
            };

            const renderBadges = (badges) => {
                if (!(badgesEl instanceof HTMLElement)) {
                    return;
                }

                badgesEl.textContent = '';
                if (!Array.isArray(badges) || badges.length === 0) {
                    return;
                }

                const wrap = document.createElement('span');
                wrap.className = 'user-badges stats-viewer-badge-list';

                badges.forEach((badge) => {
                    const name = String(badge?.name || '').trim();
                    if (name === '') {
                        return;
                    }

                    const item = document.createElement('span');
                    const description = String(badge?.description || '').trim();
                    item.className = 'user-badge';
                    item.title = description !== '' ? `${name} - ${description}` : name;

                    const imageUrl = String(badge?.image_url || '').trim();
                    if (imageUrl === '') {
                        return;
                    }

                    const image = document.createElement('img');
                    image.className = 'user-badge-image';
                    image.src = imageUrl;
                    image.alt = name;
                    image.loading = 'lazy';
                    item.appendChild(image);
                    wrap.appendChild(item);
                });

                if (wrap.children.length > 0) {
                    badgesEl.appendChild(wrap);
                }
            };

            const updateQueryString = (username, userId = null) => {
                try {
                    const url = new URL(window.location.href);
                    const normalizedId = Number(userId);
                    if (Number.isFinite(normalizedId) && normalizedId > 0) {
                        url.searchParams.set('uid', String(Math.trunc(normalizedId)));
                        url.searchParams.delete('user');
                    } else {
                        url.searchParams.set('user', username);
                        url.searchParams.delete('uid');
                    }
                    window.history.replaceState({}, '', url.toString());
                } catch (error) {
                    // no-op
                }
            };

            const updateCountryQueryString = (countryCode) => {
                try {
                    const url = new URL(window.location.href);
                    const normalized = String(countryCode || '').trim().toUpperCase();
                    if (normalized === '') {
                        url.searchParams.delete('country');
                    } else {
                        url.searchParams.set('country', normalized);
                    }
                    window.history.replaceState({}, '', url.toString());
                } catch (error) {
                    // no-op
                }
            };

            const renderPlayer = (index) => {
                if (index < 0 || index >= data.length) {
                    return;
                }

                currentIndex = index;
                const player = data[currentIndex];
                setActiveItem(player.key);
                if (welcomeEl instanceof HTMLElement) welcomeEl.hidden = true;
                if (selectedContentEl instanceof HTMLElement) selectedContentEl.hidden = false;

                renderFlag(player.flag_url || '');
                if (nameEl instanceof HTMLElement) {
                    nameEl.textContent = player.display_name || player.username;
                }
                renderBadges(player.badges || []);

                if (rankEl instanceof HTMLElement) {
                    rankEl.textContent = player.rank !== null ? `#${player.rank}` : '-';
                }
                if (scoreEl instanceof HTMLElement) {
                    scoreEl.textContent = Number(player.points || 0).toFixed(2);
                }
                if (breakdownEl instanceof HTMLElement) {
                    breakdownEl.textContent = statsTr(statsText.breakdown, {
                        main: player.main_records,
                        extended: player.extended_records,
                        legacy: player.legacy_records,
                        progress: player.total_progress_records,
                    });
                }
                if (hardestEl instanceof HTMLElement) {
                    hardestEl.textContent = String(player.hardest_label || statsText.none);
                }
                if (contribEl instanceof HTMLElement) {
                    contribEl.textContent = statsTr(statsText.contrib, {
                        created: player.created_count,
                        published: player.published_count,
                        verified: player.verified_count,
                    });
                }
                renderDemonList(mainCompletedEl, player.main_completed);
                renderDemonList(extendedCompletedEl, player.extended_completed);
                renderDemonList(legacyCompletedEl, player.legacy_completed);
                renderDemonList(createdEl, player.demons_created);
                renderDemonList(publishedEl, player.demons_published);
                renderDemonList(verifiedEl, player.demons_verified);
                renderDemonList(progressEl, player.progress_on, true);

                updateQueryString(player.username, player.user_id ?? null);

                if (detailEl instanceof HTMLElement) {
                    detailEl.classList.remove('is-updating');
                    void detailEl.offsetWidth;
                    detailEl.classList.add('is-updating');
                }
            };

            const syncVisibleList = () => {
                const query = searchInput.value.trim().toLowerCase();
                const selectedCountry = countryFilter instanceof HTMLSelectElement
                    ? countryFilter.value.trim().toUpperCase()
                    : '';
                visibleIndexes = [];

                items.forEach((item) => {
                    const key = item.getAttribute('data-player-key') || '';
                    const index = indexByKey.has(key) ? indexByKey.get(key) : -1;
                    if (index === -1) {
                        item.style.display = 'none';
                        return;
                    }

                    const haystack = String(data[index].search || '').toLowerCase();
                    const itemCountry = (item.getAttribute('data-country-code') || '').trim().toUpperCase();
                    const countryMatches = selectedCountry === '' || itemCountry === selectedCountry;
                    const visible = countryMatches && (query === '' || haystack.includes(query));
                    item.style.display = visible ? '' : 'none';
                    if (visible) {
                        visibleIndexes.push(index);
                    }
                });

                const canNavigate = visibleIndexes.length > 0;
                const selectionIsVisible = currentIndex >= 0 && visibleIndexes.includes(currentIndex);
                if (prevButton instanceof HTMLButtonElement) {
                    prevButton.disabled = !canNavigate || !selectionIsVisible || visibleIndexes.length < 2;
                }
                if (nextButton instanceof HTMLButtonElement) {
                    nextButton.disabled = !canNavigate || !selectionIsVisible || visibleIndexes.length < 2;
                }

                if (!canNavigate) {
                    return;
                }

                if (currentIndex >= 0 && !visibleIndexes.includes(currentIndex)) {
                    renderPlayer(visibleIndexes[0]);
                }
            };

            const moveSelection = (step) => {
                if (visibleIndexes.length === 0) {
                    return;
                }

                let visiblePosition = visibleIndexes.indexOf(currentIndex);
                if (visiblePosition < 0) {
                    visiblePosition = 0;
                }

                const nextPosition = (visiblePosition + step + visibleIndexes.length) % visibleIndexes.length;
                renderPlayer(visibleIndexes[nextPosition]);
            };

            items.forEach((item) => {
                const button = item.querySelector('.stats-player-button');
                if (!(button instanceof HTMLButtonElement)) {
                    return;
                }

                button.addEventListener('click', () => {
                    const key = item.getAttribute('data-player-key') || '';
                    const index = indexByKey.get(key);
                    if (typeof index === 'number') {
                        renderPlayer(index);
                    }
                });
            });

            searchInput.addEventListener('input', syncVisibleList);

            if (countryFilter instanceof HTMLSelectElement) {
                countryFilter.addEventListener('change', () => {
                    updateCountryQueryString(countryFilter.value);
                    syncVisibleList();
                });
            }

            if (clearSearch instanceof HTMLButtonElement) {
                clearSearch.addEventListener('click', () => {
                    searchInput.value = '';
                    syncVisibleList();
                    searchInput.focus();
                });
            }

            if (prevButton instanceof HTMLButtonElement) {
                prevButton.addEventListener('click', () => moveSelection(-1));
            }

            if (nextButton instanceof HTMLButtonElement) {
                nextButton.addEventListener('click', () => moveSelection(1));
            }

            document.addEventListener('change', (event) => {
                if (event.target?.id !== 'stats-demon-sort') return;
                demonSortMode = event.target.value === 'position' ? 'position' : 'alphabetical';
                if (currentIndex >= 0 && visibleIndexes.includes(currentIndex)) {
                    renderPlayer(currentIndex);
                }
            });

            syncVisibleList();
            if (currentIndex >= 0 && visibleIndexes.includes(currentIndex)) {
                renderPlayer(currentIndex);
            }
        })();
        </script>
    <?php endif; ?>
        </div>

        <aside class="stats-viewer-settings" aria-label="<?= e(t('stats.viewer_settings')) ?>">
            <?php if ($view === 'players'): ?>
            <section class="stats-viewer-setting">
                <h2><?= e(t('stats.demon_sorting')) ?></h2>
                <p><?= e(t('stats.demon_sorting_info')) ?></p>
                <label class="sr-only" for="stats-demon-sort"><?= e(t('stats.demon_sorting')) ?></label>
                <select id="stats-demon-sort">
                    <option value="alphabetical" selected><?= e(t('stats.sort_alphabetical')) ?></option>
                    <option value="position"><?= e(t('stats.sort_position')) ?></option>
                </select>
            </section>
            <?php endif; ?>

            <section class="stats-viewer-setting">
                <h2><?= e(t('stats.continent')) ?></h2>
                <p><?= e(t('stats.continent_info')) ?></p>
                <label class="sr-only" for="stats-continent-filter"><?= e(t('stats.continent')) ?></label>
                <select id="stats-continent-filter">
                    <option value="" selected><?= e(t('stats.all_continents')) ?></option>
                    <option value="asia"><?= e(t('stats.continent_asia')) ?></option>
                    <option value="europe"><?= e(t('stats.continent_europe')) ?></option>
                    <option value="australia"><?= e(t('stats.continent_australia')) ?></option>
                    <option value="africa"><?= e(t('stats.continent_africa')) ?></option>
                    <option value="north-america"><?= e(t('stats.continent_north_america')) ?></option>
                    <option value="central-america"><?= e(t('stats.continent_central_america')) ?></option>
                    <option value="south-america"><?= e(t('stats.continent_south_america')) ?></option>
                </select>
            </section>

        </aside>
    </div>
</section>
<?php render_footer(); ?>






