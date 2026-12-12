<?php
/** Plugin Name: Molavi Decision History + Admin Judgment (2026-12-12) */
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * Slice B (Mohammad, 2026-12-12 20:07 Tehran): per-product decision
 * history timeline + admin judgment loop, on top of the temporal
 * price matrix slice 1 (molavi-domain-temporal-matrix.php).
 *
 * Weight model (source-extraction-weights-2026-12-12.md):
 *   W = E x S x X x A x C
 * E eligibility gate (0/1, reason shown), S source credibility prior
 * per role, X extraction confidence, A age decay inside the role
 * window, C leave-one-out consistency vs the product's other
 * observations. Weights rank/explain observed prices only; they never
 * create a price and never loosen a hard gate (24h market, 5% band,
 * supplier 7/14d, manual 14d, no-photo-no-publish).
 *
 * Rezvan is a supplier: its catalog price is supply evidence only.
 * For the regular role E=0 and S=0, always.
 *
 * Admin judgments (admin-judgment-loop-study-2026-12-12.md) are
 * append-only receipts: the original observation is never deleted or
 * edited, a negative judgment tombstones it at read time, undo is a
 * compensating row. Learning is bounded and replayable: per judgment
 * |delta| <= 0.05, per source per day <= 0.10, floor/ceiling
 * 0.05-0.95, counters decay (90d source / 60d extraction). A judgment
 * never changes a published price directly and a confirmation does
 * NOT reset any freshness clock.
 */

function molavi_history_actions(): array {
    return [
        'confirm' => 'تأیید',
        'wrong_price' => 'قیمت غلط',
        'wrong_extraction' => 'استخراج غلط',
        'untrusted_source' => 'منبع ناموثق',
        'manual_correction' => 'اصلاح دستی',
        'undo' => 'بازگردانی قضاوت',
    ];
}

function molavi_history_reason_codes(): array {
    return ['pack_error' => 'اشتباه بسته‌بندی', 'stale_price' => 'قیمت قدیمی',
        'wrong_variant' => 'گونهٔ اشتباه', 'suspicious_source' => 'منبع مشکوک',
        'other' => 'دیگر'];
}

/** S prior per role. $kind: supplier|consumer|regular. */
function molavi_history_source_prior(string $kind, string $sourceType, string $sourceId, array $flags = []): float {
    $id = strtolower(trim($sourceId));
    if ($sourceType === 'manual' || $id === 'owner') return 1.00;
    if ($sourceType === 'reference' || $sourceType === 'catalog' || $id === 'catalog') {
        // Rezvan catalog: supplier cross-check only, never regular.
        return $kind === 'regular' || $kind === 'consumer' ? 0.0 : 0.70;
    }
    if ($sourceType === 'channel' || str_starts_with($id, '@')) {
        return $kind === 'supplier' ? 0.95 : 0.45;
    }
    $retail = ['digikala.com' => 0.90, 'torob.com' => 0.82, 'basalam.com' => 0.75];
    foreach ($retail as $domain => $prior) {
        if ($id === $domain || str_ends_with($id, '.' . $domain)) {
            return $kind === 'supplier' ? 0.30 : $prior;
        }
    }
    if (!empty($flags['candidate'])) return 0.35; // lookup-unverified display cap
    return $kind === 'supplier' ? 0.25 : 0.55;
}

/** Piecewise-linear age decay A inside the role window. */
function molavi_history_age_factor(string $kind, int $observedAt, int $now, array $flags = []): float {
    if ($observedAt <= 0) return 0.05;
    $age = max(0, $now - $observedAt);
    $anchors = match (true) {
        !empty($flags['candidate']) || !empty($flags['market_quote']) =>
            [[0, 1.00], [12 * 3600, 0.85], [24 * 3600, 0.65], [7 * 86400, 0.30]],
        $kind === 'supplier' && ($flags['source_type'] ?? '') === 'reference' =>
            [[0, 1.00], [24 * 3600, 0.80], [7 * 86400, 0.40]],
        $kind === 'supplier' =>
            [[0, 1.00], [7 * 86400, 0.90], [14 * 86400, 0.55], [30 * 86400, 0.25]],
        default => // regular / consumer, 14d clock
            [[0, 1.00], [7 * 86400, 0.90], [14 * 86400, 0.70], [30 * 86400, 0.35]],
    };
    $last = $anchors[count($anchors) - 1];
    if ($age >= $last[0]) return $last[1] * exp(-($age - $last[0]) / (30 * 86400));
    for ($i = 1; $i < count($anchors); $i++) {
        if ($age <= $anchors[$i][0]) {
            [$t0, $a0] = $anchors[$i - 1]; [$t1, $a1] = $anchors[$i];
            return $a0 + ($a1 - $a0) * (($age - $t0) / max(1, $t1 - $t0));
        }
    }
    return $last[1];
}

/** Eligibility gate E + Persian reason when ineligible. */
function molavi_history_eligibility(array $obs, int $now): array {
    $kind = (string)($obs['kind'] ?? 'regular');
    $sourceType = (string)($obs['source_type'] ?? '');
    $age = $now - (int)($obs['observed_at'] ?? 0);
    if (($sourceType === 'reference' || $sourceType === 'catalog')
        && ($kind === 'regular' || $kind === 'consumer')) {
        return [0, 'مرجع تأمین (رضوان) — قیمت عادی نیست'];
    }
    if (!empty($obs['tombstoned'])) return [0, 'با قضاوت مالک کنار گذاشته شده'];
    if (!empty($obs['candidate'])) return [0, 'نقل‌قول جست‌وجو — هنوز شمرده نمی‌شود'];
    if ($kind === 'supplier' && $age >= 14 * 86400) return [0, 'مسدود — پیام تأمین‌کننده ۱۴ روز یا بیشتر'];
    if (($kind === 'regular' || $kind === 'consumer') && $age > 14 * 86400
        && $sourceType !== 'reference') return [0, 'منقضی — بیش از ۱۴ روز'];
    if (!empty($obs['market_quote']) && $age > 24 * 3600) return [0, 'نقل‌قول بازار بیش از ۲۴ ساعت — نیازمند بازخوانی'];
    return [1, ''];
}

function molavi_history_extraction_factor(array $obs): float {
    $x = isset($obs['extraction']) && is_numeric($obs['extraction'])
        ? (float)$obs['extraction'] : 0.60;
    $match = strtolower((string)($obs['match_path'] ?? ''));
    if ($match === 'fuzzy') $x *= 0.78;
    elseif ($match === 'tolerant') $x *= 0.82;
    if (($obs['method'] ?? '') === 'model_text') $x = min($x, 0.95);
    if (!empty($obs['pack_mismatch'])) $x *= 0.85;
    return max(0.02, min(1.00, $x));
}

/**
 * Full W breakdown for one observation against same-kind peers.
 * $learnedDelta: bounded judgment-learning adjustment to S.
 */
function molavi_history_weight(array $obs, array $peers, int $now, float $learnedDelta = 0.0): array {
    $kind = (string)($obs['kind'] ?? 'regular');
    [$e, $gateReason] = molavi_history_eligibility($obs, $now);
    $prior = molavi_history_source_prior($kind, (string)($obs['source_type'] ?? ''),
        (string)($obs['source_id'] ?? ''), $obs);
    $s = $prior;
    if ($prior > 0 && $prior < 1.0) {
        $s = max(0.05, min(0.95, $prior + $learnedDelta));
        if (!empty($obs['candidate'])) $s = min($s, 0.35);
    }
    $x = molavi_history_extraction_factor($obs);
    $a = molavi_history_age_factor($kind, (int)($obs['observed_at'] ?? 0), $now,
        $obs + ['source_type' => (string)($obs['source_type'] ?? '')]);
    // C: leave-one-out vs weighted median of other eligible peers.
    $others = [];
    foreach ($peers as $peer) {
        if (!is_array($peer) || ($peer['obs_key'] ?? null) === ($obs['obs_key'] ?? null)
            && isset($obs['obs_key'])) continue;
        if ((string)($peer['kind'] ?? '') !== $kind) continue;
        [$pe] = molavi_history_eligibility($peer, $now);
        if ($pe === 0 || (int)($peer['value'] ?? 0) <= 0) continue;
        $ps = molavi_history_source_prior($kind, (string)($peer['source_type'] ?? ''),
            (string)($peer['source_id'] ?? ''), $peer);
        $others[] = ['value' => (int)$peer['value'],
            'weight' => max(0.001, $ps * molavi_history_extraction_factor($peer)
                * molavi_history_age_factor($kind, (int)($peer['observed_at'] ?? 0), $now, $peer))];
    }
    $c = 0.85; $cLabel = 'تک‌منبع';
    if ($others !== [] && (int)($obs['value'] ?? 0) > 0) {
        usort($others, static fn($p, $q) => $p['value'] <=> $q['value']);
        $total = array_sum(array_column($others, 'weight'));
        $median = $others[count($others) - 1]['value']; $seen = 0.0;
        foreach ($others as $o) { $seen += $o['weight']; if ($seen >= $total / 2) { $median = $o['value']; break; } }
        $ratio = $median > 0 ? abs((int)$obs['value'] - $median) / $median : 1.0;
        if ($ratio <= 0.05) { $c = 1.00; $cLabel = 'همخوان با بقیه'; }
        elseif ($ratio <= 0.10) { $c = 0.80; $cLabel = 'کمی دور از بقیه'; }
        elseif ($ratio <= 0.20) { $c = 0.55; $cLabel = 'دور از بقیه'; }
        else { $c = 0.30; $cLabel = 'ناسازگار با بقیه'; }
    }
    $w = $e * $s * $x * $a * $c;
    $band = $e === 0 ? 'ineligible'
        : ($w >= 0.75 ? 'strong' : ($w >= 0.55 ? 'medium' : ($w >= 0.35 ? 'weak' : 'very_weak')));
    return ['E' => $e, 'S' => round($s, 3), 'S_prior' => round($prior, 3),
        'X' => round($x, 3), 'A' => round($a, 3), 'C' => round($c, 3),
        'W' => round($w, 3), 'band' => $band, 'gate_reason' => $gateReason,
        'consistency_label' => $cLabel,
        'learned_delta' => round($s - $prior, 3)];
}

function molavi_history_obs_key(array $obs): string {
    return hash('sha256', implode('|', [
        (string)($obs['product_id'] ?? ''), (string)($obs['kind'] ?? ''),
        (string)($obs['source_id'] ?? ''), (string)(int)($obs['observed_at'] ?? 0),
        (string)(int)($obs['value'] ?? 0), (string)($obs['url'] ?? ''),
    ]));
}

/**
 * Bounded judgment learning, pure replay. $judgments: rows with
 * action, source_id, method, created_at, supersedes_judgment_id, id.
 * Returns per-source and per-extraction-bucket learned deltas with
 * the audit trail (from -> to, saturated days). Undo rows remove the
 * judgment they supersede from the replay.
 */
function molavi_history_learned_deltas(array $judgments, int $now): array {
    $undone = [];
    foreach ($judgments as $j) {
        if (($j['action'] ?? '') === 'undo' && !empty($j['supersedes_judgment_id'])) {
            $undone[(int)$j['supersedes_judgment_id']] = true;
        }
    }
    $active = array_values(array_filter($judgments, static fn($j) =>
        ($j['action'] ?? '') !== 'undo' && !isset($undone[(int)($j['id'] ?? 0)])));
    usort($active, static fn($p, $q) => ((int)($p['created_at'] ?? 0)) <=> ((int)($q['created_at'] ?? 0))
        ?: ((int)($p['id'] ?? 0)) <=> ((int)($q['id'] ?? 0)));
    $buckets = ['source' => [], 'extraction' => []];
    $apply = static function (array &$bucket, string $key, float $confirm, float $refute,
        int $at, float $halfLifeDays) use ($now): void {
        if ($key === '' || ($confirm <= 0 && $refute <= 0)) return;
        if (!isset($bucket[$key])) {
            $bucket[$key] = ['C' => 0.0, 'R' => 0.0, 'delta' => 0.0,
                'daily' => [], 'saturated_days' => [], 'judgments' => 0, 'last_at' => 0];
        }
        $b = &$bucket[$key];
        // Decay counters to this judgment's time before adding.
        if ($b['last_at'] > 0 && $at > $b['last_at']) {
            $decay = exp(-($at - $b['last_at']) / ($halfLifeDays * 86400) * log(2));
            $b['C'] *= $decay; $b['R'] *= $decay;
        }
        $b['C'] += $confirm; $b['R'] += $refute; $b['judgments']++;
        $b['last_at'] = max($b['last_at'], $at);
        // Target delta from Laplace-smoothed history, bounded step.
        $history = ($b['C'] + 1) / ($b['C'] + $b['R'] + 2);
        $target = max(-0.45, min(0.45, 0.5 * ($history - 0.5) * 2 * 0.45));
        // Neutral history (0.5) -> 0; all-confirm -> +0.45 cap target.
        $step = max(-0.05, min(0.05, $target - $b['delta']));
        $day = gmdate('Y-m-d', $at);
        $usedToday = $b['daily'][$day] ?? 0.0;
        if (abs($step) > max(0.0, 0.10 - $usedToday)) {
            $step = ($step < 0 ? -1 : 1) * max(0.0, 0.10 - $usedToday);
            $b['saturated_days'][$day] = true;
        }
        $b['daily'][$day] = $usedToday + abs($step);
        $b['delta'] = max(-0.90, min(0.90, $b['delta'] + $step));
        unset($b);
    };
    foreach ($active as $j) {
        $at = (int)($j['created_at'] ?? $now);
        $source = (string)($j['source_id'] ?? '');
        $method = (string)($j['method'] ?? '');
        $scopeAll = ($j['scope'] ?? 'product') === 'all';
        switch ((string)($j['action'] ?? '')) {
            case 'confirm':
                $apply($buckets['source'], $source, 1, 0, $at, 90);
                $apply($buckets['extraction'], $method, 1, 0, $at, 60);
                break;
            case 'wrong_price':
                $apply($buckets['source'], $source, 0, 1, $at, 90);
                break;
            case 'wrong_extraction':
                $apply($buckets['extraction'], $method, 0, 1, $at, 60);
                break;
            case 'untrusted_source':
                $apply($buckets['source'], $source, 0, $scopeAll ? 2 : 1, $at, 90);
                break;
            case 'manual_correction':
                $blame = (string)($j['reason_code'] ?? '');
                if ($blame === 'wrong_price') $apply($buckets['source'], $source, 0, 0.5, $at, 90);
                if ($blame === 'wrong_extraction') $apply($buckets['extraction'], $method, 0, 0.5, $at, 60);
                break;
        }
    }
    foreach ($buckets as &$bucket) {
        foreach ($bucket as &$b) {
            $b['delta'] = round($b['delta'], 3);
            $b['C'] = round($b['C'], 2); $b['R'] = round($b['R'], 2);
            $b['saturated_days'] = array_keys($b['saturated_days']);
            unset($b['daily']);
        }
        unset($b);
    }
    unset($bucket);
    return $buckets;
}

/** Effective S after learning, floor/ceiling 0.05-0.95. */
function molavi_history_effective_s(float $prior, float $delta): float {
    if ($prior <= 0) return 0.0;
    if ($prior >= 1.0) return 1.0;
    return max(0.05, min(0.95, $prior + $delta));
}

/* ---------------- storage (reference SQLite store) ---------------- */

function molavi_history_ensure_tables(SQLite3 $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS price_observation_judgments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        observation_key TEXT NOT NULL, product_id TEXT NOT NULL,
        kind TEXT NOT NULL DEFAULT '', source_id TEXT NOT NULL DEFAULT '',
        source_label TEXT NOT NULL DEFAULT '', method TEXT NOT NULL DEFAULT '',
        observed_at INTEGER NOT NULL DEFAULT 0, value INTEGER NOT NULL DEFAULT 0,
        url TEXT NOT NULL DEFAULT '', action TEXT NOT NULL,
        reason_code TEXT NOT NULL DEFAULT '', reason_text TEXT NOT NULL DEFAULT '',
        scope TEXT NOT NULL DEFAULT 'product',
        corrected_value INTEGER, corrected_kind TEXT NOT NULL DEFAULT '',
        actor_user_id INTEGER NOT NULL DEFAULT 0, actor_label TEXT NOT NULL DEFAULT '',
        created_at INTEGER NOT NULL, supersedes_judgment_id INTEGER,
        weight_before_json TEXT NOT NULL DEFAULT '{}',
        weight_after_json TEXT NOT NULL DEFAULT '{}',
        idempotency_key TEXT NOT NULL UNIQUE)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_judgments_product
        ON price_observation_judgments(product_id, created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_judgments_obs
        ON price_observation_judgments(observation_key)");
    $db->exec("CREATE TABLE IF NOT EXISTS market_lookup_history (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        lookup_key TEXT NOT NULL, product_id TEXT NOT NULL DEFAULT '',
        url TEXT NOT NULL DEFAULT '', provider TEXT NOT NULL DEFAULT '',
        regular_unit_price INTEGER NOT NULL DEFAULT 0,
        pack_count INTEGER NOT NULL DEFAULT 1,
        verified TEXT NOT NULL DEFAULT '', match_path TEXT NOT NULL DEFAULT '',
        checked_at INTEGER NOT NULL DEFAULT 0, recorded_at INTEGER NOT NULL,
        dedup_hash TEXT NOT NULL UNIQUE)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_lookup_history_product
        ON market_lookup_history(product_id, checked_at)");
    $db->exec("CREATE TABLE IF NOT EXISTS price_state_daily_snapshots (
        day TEXT NOT NULL, product_id TEXT NOT NULL,
        region TEXT NOT NULL DEFAULT '', binding_cause TEXT NOT NULL DEFAULT '',
        state_json TEXT NOT NULL DEFAULT '{}', captured_at INTEGER NOT NULL,
        PRIMARY KEY(day, product_id))");
}

/** Append lookup candidates to history (dedup per listing+price+day). */
function molavi_history_record_lookup(SQLite3 $db, string $lookupKey,
    string $productId, array $candidates, int $checkedAt, int $now): int {
    molavi_history_ensure_tables($db);
    $written = 0;
    foreach ($candidates as $quote) {
        if (!is_array($quote)) continue;
        $url = (string)($quote['url'] ?? '');
        $unit = (int)($quote['regular_unit_price'] ?? $quote['unit_price'] ?? 0);
        if ($url === '' || $unit <= 0) continue;
        $at = (int)($quote['verified_at'] ?? $checkedAt);
        $dedup = hash('sha256', implode('|', [$lookupKey, $url, $unit,
            gmdate('Y-m-d', max(1, $at))]));
        $result = molavi_domain_sql($db,
            'INSERT OR IGNORE INTO market_lookup_history
             (lookup_key,product_id,url,provider,regular_unit_price,pack_count,
              verified,match_path,checked_at,recorded_at,dedup_hash)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$lookupKey, $productId, $url, (string)($quote['provider'] ?? ''),
             $unit, max(1, (int)($quote['pack_count'] ?? 1)),
             (string)($quote['verified'] ?? ''), (string)($quote['match_path'] ?? ''),
             $at, $now, $dedup]);
        $written += (int)($result['changes'] ?? 0);
    }
    return $written;
}

/** Daily price_state snapshot, once per product per day. */
function molavi_history_record_price_state_daily(SQLite3 $db, array $report, int $now): int {
    molavi_history_ensure_tables($db);
    $day = gmdate('Y-m-d', $now);
    $written = 0;
    foreach ((array)($report['rows'] ?? []) as $row) {
        if (!is_array($row) || trim((string)($row['product_id'] ?? '')) === '') continue;
        $result = molavi_domain_sql($db,
            'INSERT OR IGNORE INTO price_state_daily_snapshots
             (day,product_id,region,binding_cause,state_json,captured_at)
             VALUES (?,?,?,?,?,?)',
            [$day, (string)$row['product_id'], (string)($row['region'] ?? ''),
             (string)($row['binding_cause'] ?? ''),
             json_encode($row, JSON_UNESCAPED_UNICODE), $now]);
        $written += (int)($result['changes'] ?? 0);
    }
    return $written;
}

function molavi_history_judgments_for(SQLite3 $db, ?string $productId = null): array {
    molavi_history_ensure_tables($db);
    if ($productId !== null && $productId !== '') {
        return molavi_domain_rows($db,
            'SELECT * FROM price_observation_judgments WHERE product_id=? ORDER BY created_at,id',
            [$productId]);
    }
    return molavi_domain_rows($db,
        'SELECT * FROM price_observation_judgments ORDER BY created_at,id LIMIT 5000');
}

/**
 * Record one judgment receipt. Caller enforces owner + nonce.
 * Idempotent on idempotency_key. Original observation untouched.
 */
function molavi_history_record_judgment(SQLite3 $db, array $input, int $now): array {
    molavi_history_ensure_tables($db);
    $action = (string)($input['action'] ?? '');
    if (!isset(molavi_history_actions()[$action])) {
        return ['ok' => false, 'error' => 'invalid_action'];
    }
    $idem = trim((string)($input['idempotency_key'] ?? ''));
    if ($idem === '' || strlen($idem) > 128) return ['ok' => false, 'error' => 'invalid_idempotency_key'];
    $existing = molavi_domain_row($db,
        'SELECT * FROM price_observation_judgments WHERE idempotency_key=?', [$idem]);
    if ($existing) return ['ok' => true, 'judgment' => $existing, 'already_done' => true];
    $negative = in_array($action, ['wrong_price', 'wrong_extraction', 'untrusted_source'], true);
    $reasonCode = trim((string)($input['reason_code'] ?? ''));
    if ($negative && !isset(molavi_history_reason_codes()[$reasonCode])
        && !in_array($reasonCode, ['wrong_price', 'wrong_extraction'], true)) {
        return ['ok' => false, 'error' => 'reason_required'];
    }
    $corrected = null;
    if ($action === 'manual_correction') {
        $corrected = (int)($input['corrected_value'] ?? 0);
        if ($corrected <= 0) return ['ok' => false, 'error' => 'corrected_value_required'];
    }
    $scope = ($input['scope'] ?? 'product') === 'all' && $action === 'untrusted_source'
        ? 'all' : 'product';
    molavi_domain_sql($db,
        'INSERT INTO price_observation_judgments
         (observation_key,product_id,kind,source_id,source_label,method,observed_at,
          value,url,action,reason_code,reason_text,scope,corrected_value,corrected_kind,
          actor_user_id,actor_label,created_at,supersedes_judgment_id,
          weight_before_json,weight_after_json,idempotency_key)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [(string)($input['observation_key'] ?? ''), (string)($input['product_id'] ?? ''),
         (string)($input['kind'] ?? ''), (string)($input['source_id'] ?? ''),
         (string)($input['source_label'] ?? ''), (string)($input['method'] ?? ''),
         (int)($input['observed_at'] ?? 0), (int)($input['value'] ?? 0),
         (string)($input['url'] ?? ''), $action, $reasonCode,
         mb_substr(trim((string)($input['reason_text'] ?? '')), 0, 500), $scope,
         $corrected, (string)($input['corrected_kind'] ?? $input['kind'] ?? ''),
         (int)($input['actor_user_id'] ?? 0), (string)($input['actor_label'] ?? ''),
         $now, isset($input['supersedes_judgment_id']) ? (int)$input['supersedes_judgment_id'] : null,
         json_encode($input['weight_before'] ?? [], JSON_UNESCAPED_UNICODE),
         json_encode($input['weight_after'] ?? [], JSON_UNESCAPED_UNICODE), $idem]);
    $row = molavi_domain_row($db,
        'SELECT * FROM price_observation_judgments WHERE idempotency_key=?', [$idem]);
    return ['ok' => true, 'judgment' => $row, 'already_done' => false];
}

/** Aggregate judgment report for digest/panel (no silent changes). */
function molavi_history_aggregate(array $judgments, int $now): array {
    $byAction = []; $lastDay = 0;
    foreach ($judgments as $j) {
        $byAction[(string)($j['action'] ?? '')] = ($byAction[(string)($j['action'] ?? '')] ?? 0) + 1;
        if ((int)($j['created_at'] ?? 0) >= $now - 86400) $lastDay++;
    }
    $learned = molavi_history_learned_deltas($judgments, $now);
    $moved = [];
    foreach ($learned['source'] as $source => $b) {
        if (abs((float)$b['delta']) >= 0.03) {
            $moved[] = ['source_id' => $source, 'delta' => $b['delta'],
                'confirmations' => $b['C'], 'refutations' => $b['R'],
                'judgments' => $b['judgments'],
                'explanation_fa' => 'وزن منبع ' . $source . ' به‌خاطر قضاوت‌های تو '
                    . ($b['delta'] > 0 ? 'بالا' : 'پایین') . ' رفت'];
        }
    }
    return ['total' => count($judgments), 'last_24h' => $lastDay,
        'by_action' => $byAction, 'sources_moved' => $moved,
        'learned' => $learned];
}

/**
 * Build one product's timeline payload from already-collected
 * observations + decision events + judgments. Pure compute.
 * $decisions: rows [at, actor, summary_fa, provenance, ref]
 */
function molavi_history_build_timeline(string $productId, array $observations,
    array $decisions, array $judgments, int $now): array {
    $learned = molavi_history_learned_deltas($judgments, $now);
    $undone = [];
    foreach ($judgments as $j) {
        if (($j['action'] ?? '') === 'undo' && !empty($j['supersedes_judgment_id'])) {
            $undone[(int)$j['supersedes_judgment_id']] = true;
        }
    }
    $judgmentByObs = [];
    foreach ($judgments as $j) {
        if (isset($undone[(int)($j['id'] ?? 0)])) continue;
        $judgmentByObs[(string)($j['observation_key'] ?? '')][] = $j;
    }
    $obs = [];
    foreach ($observations as $o) {
        if (!is_array($o) || (string)($o['product_id'] ?? '') !== $productId) continue;
        $o['obs_key'] = $o['obs_key'] ?? molavi_history_obs_key($o);
        $mine = $judgmentByObs[$o['obs_key']] ?? [];
        $tombstoned = false; $confirmed = false;
        foreach ($mine as $j) {
            if (in_array($j['action'], ['wrong_price', 'wrong_extraction',
                'untrusted_source', 'manual_correction'], true)) $tombstoned = true;
            if ($j['action'] === 'confirm') $confirmed = true;
        }
        $o['tombstoned'] = $tombstoned;
        $o['owner_confirmed'] = $confirmed;
        $obs[] = $o;
    }
    // Manual corrections become new manual observations (superseding).
    foreach ($judgments as $j) {
        if (($j['action'] ?? '') !== 'manual_correction'
            || isset($undone[(int)($j['id'] ?? 0)])
            || (int)($j['corrected_value'] ?? 0) <= 0
            || (string)($j['product_id'] ?? '') !== $productId) continue;
        $manual = ['product_id' => $productId,
            'kind' => (string)($j['corrected_kind'] ?: $j['kind'] ?: 'regular'),
            'value' => (int)$j['corrected_value'], 'source_type' => 'manual',
            'source_id' => 'owner', 'source_label' => 'اصلاح دستی مالک',
            'url' => '', 'observed_at' => (int)$j['created_at'],
            'method' => 'human', 'extraction' => 1.0, 'pack_count' => 1,
            'supersedes' => (string)$j['observation_key']];
        $manual['obs_key'] = molavi_history_obs_key($manual);
        $obs[] = $manual;
    }
    usort($obs, static fn($p, $q) => ((int)$p['observed_at']) <=> ((int)$q['observed_at']));
    $rows = [];
    foreach ($obs as $o) {
        $delta = (float)($learned['source'][(string)($o['source_id'] ?? '')]['delta'] ?? 0)
            + (float)($learned['extraction'][(string)($o['method'] ?? '')]['delta'] ?? 0) * 0.5;
        $weight = molavi_history_weight($o, $obs, $now, $delta);
        $rows[] = [
            'obs_key' => $o['obs_key'], 'kind' => (string)$o['kind'],
            'value' => (int)$o['value'], 'pack_count' => (int)($o['pack_count'] ?? 1),
            'observed_at' => (int)$o['observed_at'],
            'age_days' => round(max(0, $now - (int)$o['observed_at']) / 86400, 1),
            'source_id' => (string)($o['source_id'] ?? ''),
            'source_label' => (string)($o['source_label'] ?? $o['source_id'] ?? ''),
            'source_type' => (string)($o['source_type'] ?? ''),
            'method' => (string)($o['method'] ?? ''),
            'url' => (string)($o['url'] ?? ''),
            'candidate' => !empty($o['candidate']),
            'tombstoned' => !empty($o['tombstoned']),
            'owner_confirmed' => !empty($o['owner_confirmed']),
            'weight' => $weight,
            'judgments' => array_map(static fn($j) => [
                'id' => (int)$j['id'], 'action' => (string)$j['action'],
                'action_fa' => molavi_history_actions()[(string)$j['action']] ?? (string)$j['action'],
                'reason_code' => (string)($j['reason_code'] ?? ''),
                'reason_text' => (string)($j['reason_text'] ?? ''),
                'actor_label' => (string)($j['actor_label'] ?? ''),
                'created_at' => (int)$j['created_at'],
                'corrected_value' => isset($j['corrected_value']) ? (int)$j['corrected_value'] : null,
            ], $judgmentByObs[$o['obs_key']] ?? []),
        ];
    }
    // Sparkline per kind: chronological eligible+tombstoned points.
    $spark = [];
    foreach ($rows as $row) {
        $spark[$row['kind']][] = ['at' => $row['observed_at'], 'value' => $row['value'],
            'tombstoned' => $row['tombstoned'], 'W' => $row['weight']['W']];
    }
    // چرا این قیمت: strongest eligible observation per kind.
    $why = [];
    foreach (['supplier', 'consumer', 'regular'] as $kind) {
        $eligible = array_values(array_filter($rows, static fn($r) =>
            $r['kind'] === $kind && $r['weight']['E'] === 1));
        if ($eligible === []) {
            $why[$kind] = ['value' => null,
                'text_fa' => 'قیمت معتبر فعلی برای این نقش نداریم'];
            continue;
        }
        usort($eligible, static fn($p, $q) => $q['weight']['W'] <=> $p['weight']['W']);
        $top = $eligible[0];
        $why[$kind] = ['value' => $top['value'], 'source_label' => $top['source_label'],
            'W' => $top['weight']['W'], 'observed_at' => $top['observed_at'],
            'text_fa' => 'قوی‌ترین مدرک فعلی: ' . $top['source_label'] . ' با وزن '
                . $top['weight']['W'] . ' (' . $top['weight']['consistency_label'] . ')'];
    }
    $firstAt = $rows ? min(array_column($rows, 'observed_at')) : null;
    $gaps = ['نقل‌قول‌های بازار پیش از شروع ثبت سابقهٔ جست‌وجو فقط آخرین جست‌وجو را نشان می‌دهند؛ سابقهٔ قبلی نگه داشته نشده است.'];
    if ($firstAt !== null) {
        $gaps[] = 'سابقهٔ ثبت‌شده از ' . gmdate('Y-m-d', $firstAt)
            . ' شروع می‌شود؛ پیش از آن داده‌ای در سیستم نیست (نه اینکه اتفاقی نیفتاده).';
    }
    $decisionRows = [];
    foreach ($decisions as $d) {
        if (!is_array($d)) continue;
        $decisionRows[] = ['at' => (int)($d['at'] ?? 0),
            'actor' => (string)($d['actor'] ?? 'system'),
            'summary_fa' => (string)($d['summary_fa'] ?? ''),
            'provenance' => (string)($d['provenance'] ?? 'unknown'),
            'ref' => (string)($d['ref'] ?? '')];
    }
    usort($decisionRows, static fn($p, $q) => $p['at'] <=> $q['at']);
    return ['ok' => true, 'product_id' => $productId, 'generated_at' => $now,
        'observations' => $rows, 'decisions' => array_slice($decisionRows, -100),
        'sparkline' => $spark, 'why' => $why, 'gaps_fa' => $gaps,
        'history_from' => $firstAt,
        'aggregate' => molavi_history_aggregate($judgments, $now),
        'note_fa' => 'قضاوت تو قیمت منتشرشده را مستقیم عوض نمی‌کند؛ از مسیر تعارض/بازبینی می‌رود. تأیید، ساعت تازگی را ریست نمی‌کند.'];
}

/**
 * Live per-product history: sheet offers + reference store rows +
 * lookup history + autopilot decisions + judgments. Best-effort.
 */
function molavi_history_live_product(string $productId, int $now): array {
    $observations = []; $decisions = []; $judgments = []; $lookupKey = '';
    try {
        $tables = function_exists('molavi_domain_sheets')
            ? molavi_domain_sheets(['Products', 'Offers'], true) : [];
        // Lookup history is keyed by identity hash (no product_id at
        // write time); resolve this product's key the same way the
        // temporal matrix maps lookup candidates.
        if (function_exists('molavi_domain_records')
            && function_exists('molavi_domain_market_identity')
            && function_exists('molavi_domain_hash')) {
            foreach (molavi_domain_records($tables['Products'] ?? []) as $record) {
                if (trim((string)($record['Product ID'] ?? '')) !== $productId) continue;
                try { $identity = molavi_domain_market_identity($record); }
                catch (Throwable $e) { $identity = null; }
                if ($identity) $lookupKey = molavi_domain_hash($identity);
                break;
            }
        }
        $offers = function_exists('molavi_domain_records')
            ? molavi_domain_records($tables['Offers'] ?? []) : [];
        $mine = array_values(array_filter($offers, static fn($o) =>
            is_array($o) && trim((string)($o['Product ID'] ?? '')) === $productId));
        if (function_exists('molavi_temporal_from_offers')) {
            $observations = molavi_temporal_from_offers($mine, $now);
        }
    } catch (Throwable $e) { /* offers stay empty */ }
    try {
        if (function_exists('molavi_domain_read')) {
            $store = molavi_domain_read('reference', static function (SQLite3 $db) use ($productId, $lookupKey): array {
                molavi_history_ensure_tables($db);
                $out = ['tracked' => [], 'events' => [], 'matches' => [],
                    'lookup_history' => [], 'judgments' => [], 'snapshots' => []];
                $queries = [
                    'tracked' => ['SELECT product_id,url,regular_price,verified_at,checked_at,changed_at,matched_by
                        FROM market_product_sources WHERE product_id=?', [$productId]],
                    'events' => ['SELECT product_id,kind,regular_price,actor,occurred_at
                        FROM market_source_events WHERE product_id=? ORDER BY occurred_at DESC LIMIT 200', [$productId]],
                    'matches' => ['SELECT product_id,source,status,url,merchant,regular_price,pack_count,
                        price_role,name_similarity,verified_at,checked_at,created_at
                        FROM reference_product_matches WHERE product_id=?', [$productId]],
                    'lookup_history' => ['SELECT * FROM market_lookup_history
                        WHERE product_id=? OR (? != \'\' AND lookup_key=?)
                        ORDER BY checked_at DESC LIMIT 200',
                        [$productId, $lookupKey, $lookupKey]],
                    'snapshots' => ['SELECT day,region,binding_cause,captured_at
                        FROM price_state_daily_snapshots WHERE product_id=? ORDER BY day DESC LIMIT 90', [$productId]],
                ];
                foreach ($queries as $key => [$sql, $params]) {
                    try { $out[$key] = molavi_domain_rows($db, $sql, $params); }
                    catch (Throwable $e) { $out[$key] = []; }
                }
                try { $out['judgments'] = molavi_history_judgments_for($db); }
                catch (Throwable $e) { $out['judgments'] = []; }
                return $out;
            });
            if (is_array($store)) {
                $judgments = $store['judgments'] ?? [];
                if (function_exists('molavi_temporal_from_store_rows')) {
                    $observations = array_merge($observations,
                        molavi_temporal_from_store_rows($store['tracked'] ?? [],
                            $store['events'] ?? [], $store['matches'] ?? [], $now));
                }
                foreach (($store['lookup_history'] ?? []) as $row) {
                    $domain = function_exists('molavi_temporal_domain')
                        ? molavi_temporal_domain((string)($row['url'] ?? '')) : '';
                    $observations[] = ['product_id' => $productId, 'kind' => 'regular',
                        'value' => (int)$row['regular_unit_price'], 'pack_count' => 1,
                        'source_type' => 'market',
                        'source_id' => $domain !== '' ? $domain : (string)($row['provider'] ?? 'market'),
                        'source_label' => $domain !== '' ? $domain : (string)($row['provider'] ?? 'بازار'),
                        'url' => (string)($row['url'] ?? ''),
                        'observed_at' => (int)$row['checked_at'],
                        'method' => ($row['verified'] ?? '') === 'page' ? 'page_read'
                            : (($row['verified'] ?? '') === 'snippet' ? 'snippet' : 'listing_fetch'),
                        'extraction' => 0.70, 'candidate' => true, 'market_quote' => true,
                        'match_path' => (string)($row['match_path'] ?? '')];
                }
                foreach (($store['snapshots'] ?? []) as $snap) {
                    $decisions[] = ['at' => (int)$snap['captured_at'], 'actor' => 'system',
                        'summary_fa' => 'وضعیت روزانه ' . $snap['day'] . ': ' . $snap['region']
                            . ($snap['binding_cause'] ? ' · ' . $snap['binding_cause'] : ''),
                        'provenance' => 'live', 'ref' => 'price_state_daily'];
                }
            }
        }
    } catch (Throwable $e) { /* store stays empty */ }
    try {
        if (function_exists('molavi_domain_read')) {
            $log = molavi_domain_read('pipeline', static fn(SQLite3 $db) =>
                molavi_domain_rows($db,
                    "SELECT id,rule_id,gate,action,result,verdict_reason,provenance,created_at
                     FROM autopilot_log WHERE product_id=? ORDER BY created_at DESC LIMIT 100",
                    [$productId]));
            foreach ((array)$log as $row) {
                $decisions[] = ['at' => (int)$row['created_at'],
                    'actor' => 'autopilot:' . (string)($row['rule_id'] ?? ''),
                    'summary_fa' => trim((string)($row['gate'] ?? '') . ' · '
                        . (string)($row['action'] ?? '') . ' · '
                        . (string)($row['result'] ?? '')
                        . ((string)($row['verdict_reason'] ?? '') !== ''
                            ? ' — ' . (string)$row['verdict_reason'] : '')),
                    'provenance' => (string)($row['provenance'] ?? 'unknown'),
                    'ref' => 'autopilot_log:' . (int)$row['id']];
            }
        }
    } catch (Throwable $e) { /* decisions stay partial */ }
    foreach ($judgments as $j) {
        if ((string)($j['product_id'] ?? '') !== $productId) continue;
        $decisions[] = ['at' => (int)$j['created_at'], 'actor' => 'owner',
            'summary_fa' => 'قضاوت مالک: '
                . (molavi_history_actions()[(string)$j['action']] ?? (string)$j['action'])
                . ' — ' . (string)($j['source_label'] ?? ''),
            'provenance' => 'live', 'ref' => 'judgment:' . (int)$j['id']];
    }
    return molavi_history_build_timeline($productId, $observations, $decisions, $judgments, $now);
}
