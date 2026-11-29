<?php
declare(strict_types=1);

define('ABSPATH', '/synthetic/');
function add_action(...$args) {}
function add_filter(...$args) {}

foreach (['state-host', 'domain-core', 'domain-publisher', 'domain-autopilot'] as $file) {
    require __DIR__ . '/../shop-wp/molavi-shop/runtime-host/molavi-' . $file . '.php';
}

$db = new SQLite3(':memory:');
$db->enableExceptions(true);
$db->exec("CREATE TABLE autopilot_log (
    rule_id TEXT, gate TEXT, action TEXT, result TEXT, provenance TEXT, created_at REAL
)");
$db->exec("CREATE TABLE autopilot_admission_rollout (
    id INTEGER PRIMARY KEY, stage TEXT, admitted_total INTEGER, admitted_today INTEGER, day TEXT, updated_at REAL
)");
$start = (float) strtotime('2026-11-29T00:00:00Z');
$record = static function (string $result, float $at, string $rule = 'gA', string $provenance = 'live') use ($db): void {
    molavi_domain_sql($db, 'INSERT INTO autopilot_log VALUES (?, ?, ?, ?, ?, ?)',
        [$rule, 'admission', 'live', $result, $provenance, $at]);
};
$read = static fn(): array => molavi_domain_autopilot_admission_rollout($db, $start, 5, $start + 200.0);
$expect = static function (array $result, int $used, int $remaining): void {
    if ($result['today'] !== $used || $result['remaining'] !== $remaining || $result['allowed'] !== ($remaining > 0)) {
        throw new RuntimeException('admission allowance differs from the successful admissions');
    }
};

$record('admitted', $start - 1.0);
$record('admitted', $start + 1.0);
$record('admitted', $start + 2.0);
$record('overridden', $start + 3.0);
$record('reheld', $start + 4.0, '');
$record('reheld', $start + 5.0, '');
$record('admitted', $start + 6.0, 'gA', 'test');
molavi_domain_autopilot_admission_rollout_write($db, [
    'stage' => 'open', 'total' => 4, 'today' => 3, 'day' => '2026-11-29',
], $start);
$expect($read(), 3, 2);

$record('reverted', $start + 10.0);
$expect($read(), 4, 1);
$record('admitted', $start + 11.0);
$expect($read(), 5, 0);

$db->exec('DELETE FROM autopilot_admission_rollout');
$expect($read(), 5, 0);
$nextDay = $start + 86400.0;
$expect(molavi_domain_autopilot_admission_rollout($db, $nextDay, 5, $nextDay + 1.0), 0, 5);
$emptyDigest = molavi_domain_reference_match_digest_since($db, null);
if ($emptyDigest['entries'] !== []) {
    throw new RuntimeException('an installation without match tables should have an empty digest');
}
$product=['Latest Offer ID'=>'accepted','Sale Price'=>68750,'Previous Sale Price'=>1650000,'Original Message'=>'selected',
    'Package Count'=>24,'Currency'=>'IRT'];
$offer=['Offer ID'=>'accepted','Sale Price'=>68750,'Package Price'=>1650000,'Original Message'=>'selected',
    'Package Count'=>24,'Price Type'=>'unit','Currency'=>'IRT'];
if(!molavi_domain_autopilot_carton_equivalent($product,$offer)
    ||molavi_domain_autopilot_carton_equivalent($product,array_replace($offer,['Offer ID'=>'other']))
    ||molavi_domain_autopilot_carton_equivalent($product,array_replace($offer,['Package Count'=>'24.1']))
    ||molavi_domain_autopilot_carton_equivalent($product,array_replace($offer,['Package Price'=>1649999]))
    ||molavi_domain_autopilot_carton_equivalent($product,array_replace($offer,['Currency'=>'IRR']))) {
    throw new RuntimeException('carton equivalence must preserve the accepted offer, unit basis, count and currency');
}
echo "PASS live admission caps, re-holds, UTC rollover, empty match digest, and carton price basis\n";
