<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/autoload.php';

use CNA\Api\AiApi;
use CNA\Api\ReplayApi;
use CNA\App\CampaignStore;
use CNA\App\Config;
use CNA\App\Database;
use CNA\Data\DataLoader;

$check = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException($label);
    }
    echo "[PASS] $label\n";
};

$config = Config::defaults();
$config['database']['name'] = 'postgres';
$admin = Database::connect($config);
$check(str_starts_with(pg_version($admin)['server'], '17.'), 'PostgreSQL 17');
$name = 'cna_telemetry_' . bin2hex(random_bytes(6));
Database::query($admin, "CREATE DATABASE $name");
try {
    $config['database']['name'] = $name;
    $db = Database::connect($config);
    $root = dirname(__DIR__);
    foreach (Database::SCHEMA_MIGRATIONS as $version) {
        Database::query($db, file_get_contents("$root/sql/$version.sql"));
    }
    $store = new CampaignStore($db);
    $data = new DataLoader("$root/data", $root);
    $ai = new AiApi($store, $data, $config);
    $replay = new ReplayApi($store, $data);
    $state = ['turn' => 1, 'opstage' => 1, 'victory' => ['axis_vp' => 2, 'cw_vp' => 1]];
    $id = $store->createCampaign(['name' => 'War diary', 'state' => $state])['id'];
    $store->createCheckpoint($id, 'manual', 'Opening');
    $empty = $ai->telemetry($id);
    $check($empty['total_calls'] === 0 && $empty['fallback_rate'] == 0 && $empty['avg_latency_ms'] == 0
        && $empty['jev']['override_rate'] == 0 && $empty['by_model'] === [], 'Empty campaign');
    $check($replay->aarBooklet($id)['council_quotes'] === [], 'Empty diary');

    $axis = ['side' => 'axis', 'provider' => 'openrouter', 'model' => 'deepseek/deepseek-v3.2'];
    $store->recordCouncilSession($id, ['side' => 'axis', 'rounds_count' => 3]);
    $store->addAiMessage($id, $axis + ['kind' => 'directive', 'content' => 'Hold the pass.', 'latency_ms' => 120,
        'structured' => ['council_round' => 3, 'commander_archetype' => 'bold', 'operation_name' => 'Torch']]);
    $store->addAiMessage($id, $axis + ['role' => 'air', 'kind' => 'disagreement', 'content' => 'We need fuel.',
        'structured' => ['council_round' => 2], 'latency_ms' => 0]);
    $store->addAiMessage($id, $axis + ['kind' => 'disagreement', 'content' => 'Duplicate',
        'structured' => ['council_round' => 1, 'disagreement' => 'Duplicate']]);
    $store->addAiMessage($id, ['side' => 'axis', 'provider' => 'human', 'content' => 'Human order']);
    $store->addAiMessage($id, ['side' => 'axis', 'provider' => 'mock-fallback', 'model' => 'mock',
        'content' => 'Boilerplate', 'latency_ms' => 500]);
    $store->addAiMessage($id, ['side' => 'cw', 'provider' => 'openrouter', 'model' => 'google/gemini-2.5-flash',
        'content' => 'Private orders', 'latency_ms' => 80, 'structured' => ['council_round' => 2]]);
    $store->recordAiDecision($id, ['side' => 'axis', 'source' => 'provider', 'provider' => 'jev',
        'decision_key' => 'initiative', 'baseline_id' => 'hold', 'chosen_id' => 'attack', 'confidence' => 0.8, 'latency_ms' => 25]);
    $store->recordAiDecision($id, ['side' => 'cw', 'source' => 'baseline', 'decision_key' => 'private_key']);
    $t = $ai->telemetry($id);
    $check($t['total_calls'] === 4 && $t['real_llm_calls'] === 3 && $t['fallback_rate'] === 0.25
        && $t['avg_latency_ms'] == 100 && $t['councils_count'] === 1 && $t['rebuttals_count'] === 2, 'Weighted totals');
    $check($t['by_model'][0]['calls'] === 2 && $t['by_side']['axis']['avg_latency_ms'] == 120
        && $t['by_side']['cw']['calls'] === 1 && $t['estimated'] && $t['est_cost_usd'] > 0
        && $t['est_completion_tokens'] === 12, 'Models, side latency and token estimates');
    $check($t['jev']['by_key']['initiative']['overrides'] === 1 && $t['jev']['avg_confidence'] === 0.8
        && $t['jev']['baseline'] === 1 && $t['jev']['avg_latency_ms'] == 25, 'JEV overrides and provider averages');

    $state['turn'] = 2;
    $state['victory'] = ['axis_vp' => 9, 'cw_vp' => 4, 'status' => 'axis_victory', 'level' => 'tactical'];
    $store->saveCampaignState($id, $state);
    $store->appendEvents($id, [
        ['category' => 'combat', 'actor' => 'axis', 'summary' => 'Close Assault at A1234'],
        ['category' => 'logistics', 'actor' => 'unit:it:1', 'cause' => 'italian_pasta_shortage'],
        ['category' => 'air', 'actor' => 'sq:cw:1', 'cause' => 'assign_air_mission'],
        ['category' => 'ai', 'actor' => 'cw:cinc', 'cause' => 'staff_directive', 'summary' => 'Private plan'],
        ['category' => 'combat', 'actor' => 'cw', 'cause' => 'barrage'],
    ]);
    Database::query($db, "INSERT INTO cna_ai_credibility (campaign_id, side, role, score, last_reason)
        VALUES ($1,'axis','air',65,'Air cover'), ($1,'cw','cinc',90,'Private assessment')", [$id]);
    $book = $replay->aarBooklet($id, 'both');
    $check(array_column($book['vp_timeline'], 'axis_vp') === [2.0, 9.0] && $book['status'] === 'axis_victory'
        && $book['victory']['cw_vp'] == 4, 'Checkpoint and live victory points');
    $check(count($book['turning_points']) === 2 && $book['stats']['close_assaults'] === 1
        && $book['stats']['pasta_short'] === 1 && $book['stats']['combats'] === 2, 'Turning points and event counts');
    $check($book['credibility_leaderboard'][0]['side'] === 'cw' && count($book['council_quotes']) === 3
        && $book['council_quotes'][0]['operation_name'] === 'Torch' && $book['ai_summary']['jev_overrides'] === 1,
        'Credibility, real quotes, directive priority and AI summary');

    $store->saveCampaignState($id, ['mode' => 'player', 'human_side' => 'axis'] + $state);
    foreach (['cw' => 'cw', 'all' => 'both'] as $side => $view) {
        $t = $ai->telemetry($id, $side);
        $book = $replay->aarBooklet($id, $view);
        $json = json_encode([$t, $book], JSON_THROW_ON_ERROR);
        $check($t['side'] === 'axis' && array_keys($t['by_side']) === ['axis'] && $t['jev']['total'] === 1
            && $book['perspective'] === 'axis' && $book['ai_summary']['real_llm_calls'] === 2
            && count($book['turning_points']) === 1 && $book['stats']['barrages'] === 0
            && $book['stats']['pasta_short'] === 1 && $book['stats']['air_missions'] === 0
            && !preg_match('/gemini|private/i', $json), "Player isolation for $side / $view");
    }
} finally {
    if (isset($db)) {
        pg_close($db);
    }
    Database::query($admin, "DROP DATABASE $name");
    pg_close($admin);
}
