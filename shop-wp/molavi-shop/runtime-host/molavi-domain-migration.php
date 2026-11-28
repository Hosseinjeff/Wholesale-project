<?php
/** Plugin Name: Molavi Migration Foundations (Slice 0) */
declare(strict_types=1);
defined('ABSPATH') || exit;

/**
 * Slice 0 — foundations + parity harness (extraction migration).
 *
 * Standing principle (owner): lighten the server load — every piece of work
 * that can run in WordPress runs in WordPress; Railway keeps only what
 * cannot run in WP, i.e. the raw model call (Google 403s the staging host's
 * IP). Nothing in this file adds load to Railway: the extraction-host flag
 * is a WP option, the corpus is read through the WP Sheets client, the
 * comparison runs in WP, and the harness never writes to Sheets or changes
 * any product state. The only Railway contact in Slice 0 was a one-off
 * verification read of the staging service's environment (PIPELINE_STATE_HOST
 * = 'wordpress'), not ongoing load.
 *
 * Behaviour change in this slice: none. The flag exists and reads
 * 'railway'; nothing branches on it yet — that is Slice 2. Rollback is a
 * non-issue: deleting this file and the corpus removes the slice entirely.
 */

/** Extraction custody: 'railway' (today) or 'wordpress' (Slice 2+). Defaults to railway; unknown values fail closed to railway. */
function molavi_domain_extraction_host(): string {
    $host = get_option('molavi_extraction_host', 'railway');
    return in_array($host, ['railway', 'wordpress'], true) ? $host : 'railway';
}

function molavi_domain_parity_corpus_path(): string {
    return molavi_state_root() . '/parity-corpus.json';
}

/** The replay corpus: real supplier messages + their live Offers rows, captured at Slice 0. Read-only. */
function molavi_domain_parity_corpus(): array {
    $path = molavi_domain_parity_corpus_path();
    if (!is_file($path)) molavi_domain_fail('parity_corpus_missing', 503);
    $data = json_decode((string) file_get_contents($path), true, 128, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !isset($data['entries']) || !is_array($data['entries'])) molavi_domain_fail('parity_corpus_invalid', 503);
    return $data;
}

/**
 * Field tiers for the row diff.
 * strict: produced by extraction itself — must match exactly.
 * info: written by later processes (reference matching, confirmations,
 *   price scaling, owner decisions) — reported, never fail. Slice 2
 *   promotes fields to strict as the port proves it produces them.
 *   'Product ID' sits in info: its derivation at extraction time is
 *   unconfirmed; promote it once Slice 2 shows extraction produces it.
 *   'Offer ID' is batch-dependent; only its message:index suffix is
 *   compared, as info.
 * ignored: traceability only. Any field in neither tier is reported as
 *   info (headers moved on) and never fails.
 */
function molavi_domain_parity_field_tiers(): array {
    return [
        'strict' => ['Product Name', 'Channel', 'Channel Username', 'Sale Price', 'Consumer Price', 'Price', 'Actual Price', 'Price Type', 'Currency', 'Packaging', 'Volume', 'Category', 'Variation Type', 'Stock Status', 'Description', 'Status', 'Review Reason', 'Extraction Confidence Score', 'Confidence', 'Message ID', 'Message Timestamp', 'Original Message', 'Package Price', 'Min Qty', 'Image File ID', 'Image File Unique ID', 'Brand', 'Weight', 'Package Count', 'Media OCR Text'],
        'info' => ['Offer ID', 'Batch ID', 'Import Timestamp', 'Forwarded By', 'Reference Snapshot ID', 'Reference Match State', 'Reference Match ID', 'Reference Price Role Hint', 'Reference Decision ID', 'Reference Usage Warning', 'Derived From Offer ID', 'Owner Decision ID', 'Owner Decision Actor', 'Owner Decision At', 'Detected Price', 'Price Anchor Type', 'Price Anchor ID', 'Price Anchor Name', 'Price Anchor Match Score', 'Price Scale Method', 'Price Scale Status', 'Price Scale Reason', 'Historical Median Unit Price', 'Category Reference Count', 'Source Post URL', 'Reference Approval State', 'Reference Price Change Percent', 'Reference Price Checked At', 'Source Timestamp Basis', 'Source Post Created At', 'Source Post Updated At', 'Product ID'],
        'ignored' => ['_sheet_row'],
    ];
}

/** Canonical form for comparison: numbers compare numerically (95000 == '95,000' == 95000.0), everything else as trimmed strings. */
function molavi_domain_parity_normalize($value): string {
    $s = trim((string) ($value ?? ''));
    if ($s === '') return '';
    $clean = str_replace([',', '٬', ' '], '', molavi_domain_digits($s));
    if (is_numeric($clean)) {
        $f = (float) $clean;
        return $f == (int) $f ? (string) (int) $f : rtrim(rtrim(number_format($f, 10, '.', ''), '0'), '.');
    }
    return $s;
}

function molavi_domain_parity_row_key(array $row): string {
    return (string) ($row['Product Name'] ?? '') . '|' . (string) ($row['Variation Type'] ?? '');
}

/** Field-by-field diff of produced rows against expected rows. Rows match by (Product Name, Variation Type) in order; leftovers are missing/extra. */
function molavi_domain_parity_diff(array $expected, array $produced): array {
    $tiers = molavi_domain_parity_field_tiers();
    $strict = array_fill_keys($tiers['strict'], true);
    $info = array_fill_keys($tiers['info'], true);
    $ignored = array_fill_keys($tiers['ignored'], true);
    $pool = [];
    foreach ($produced as $row) $pool[molavi_domain_parity_row_key($row)][] = $row;
    $missing = []; $fieldDiffs = []; $infoDiffs = []; $matched = 0;
    foreach ($expected as $exp) {
        $key = molavi_domain_parity_row_key($exp);
        if (empty($pool[$key])) { $missing[] = $key; continue; }
        $got = array_shift($pool[$key]);
        $matched++;
        foreach (array_unique(array_merge(array_keys($exp), array_keys($got))) as $field) {
            if (isset($ignored[$field])) continue;
            $e = molavi_domain_parity_normalize($exp[$field] ?? '');
            $g = molavi_domain_parity_normalize($got[$field] ?? '');
            if ($e === $g) continue;
            $diff = ['row' => $key, 'field' => $field, 'expected' => $exp[$field] ?? '', 'produced' => $got[$field] ?? ''];
            if (isset($strict[$field])) { $fieldDiffs[] = $diff; continue; }
            if ($field === 'Offer ID') {
                // Batch-dependent: compare the message:index suffix only.
                $es = (string) ($exp[$field] ?? ''); $gs = (string) ($got[$field] ?? '');
                $es = strpos($es, ':') !== false ? substr($es, strpos($es, ':') + 1) : $es;
                $gs = strpos($gs, ':') !== false ? substr($gs, strpos($gs, ':') + 1) : $gs;
                if ($es === $gs) continue;
                $diff['expected'] = $es; $diff['produced'] = $gs;
            }
            $infoDiffs[] = $diff;
        }
    }
    $extra = [];
    foreach ($pool as $key => $rows) foreach ($rows as $row) $extra[] = $key;
    return ['matched' => $matched, 'missing' => $missing, 'extra' => $extra, 'field_diffs' => $fieldDiffs, 'info_diffs' => $infoDiffs];
}

/**
 * Run the corpus through an extractor and diff every message.
 * $extract receives one corpus entry and returns its Offers rows as field
 * maps (same shape as the expected rows, minus _sheet_row). A message passes
 * only when every strict field matches and no rows are missing or extra.
 * The runner writes nothing to Sheets and changes no product state.
 */
function molavi_domain_parity_run(array $corpus, callable $extract): array {
    $results = []; $passed = 0; $byClass = [];
    foreach ($corpus['entries'] as $entry) {
        $produced = $extract($entry);
        if (!is_array($produced)) molavi_domain_fail('parity_extractor_invalid', 500);
        $diff = molavi_domain_parity_diff($entry['expected_rows'] ?? [], $produced);
        $ok = empty($diff['missing']) && empty($diff['extra']) && empty($diff['field_diffs']);
        if ($ok) $passed++;
        $class = (string) ($entry['class'] ?? 'general');
        $byClass[$class]['total'] = ($byClass[$class]['total'] ?? 0) + 1;
        if ($ok) $byClass[$class]['passed'] = ($byClass[$class]['passed'] ?? 0) + 1;
        $results[] = [
            'message_id' => $entry['message_id'] ?? '',
            'class' => $class,
            'channel' => $entry['channel'] ?? '',
            'timestamp' => $entry['timestamp'] ?? null,
            'status' => $ok ? 'pass' : 'fail',
            'expected_rows' => count($entry['expected_rows'] ?? []),
            'produced_rows' => count($produced),
            'matched' => $diff['matched'],
            'missing' => $diff['missing'],
            'extra' => $diff['extra'],
            'field_diffs' => $diff['field_diffs'],
            'info_diffs' => $diff['info_diffs'],
        ];
    }
    $total = count($results);
    return ['summary' => ['total' => $total, 'passed' => $passed, 'failed' => $total - $passed, 'by_class' => $byClass], 'results' => $results];
}

/** Slice 0 baseline extractor: re-reads the live Offers rows for the message. Read-only; loads the sheet once per request. */
function molavi_domain_parity_reference_extractor(): callable {
    $byMessage = null;
    return static function(array $entry) use (&$byMessage): array {
        if ($byMessage === null) {
            $byMessage = [];
            $rows = molavi_domain_records(molavi_domain_sheets(['Offers'], true, true)['Offers'] ?? []);
            foreach ($rows as $row) $byMessage[(string) ($row['Message ID'] ?? '')][] = $row;
        }
        return $byMessage[(string) ($entry['message_id'] ?? '')] ?? [];
    };
}

/** Negative control: produces no rows. Must pass exactly the non_product entries and fail the rest. */
function molavi_domain_parity_empty_extractor(): callable {
    return static fn(array $entry): array => [];
}

/** Mutation control: reference rows with one strict field perturbed. Must fail exactly one message, naming the field. */
function molavi_domain_parity_mutated_extractor(): callable {
    $ref = molavi_domain_parity_reference_extractor();
    $done = false;
    return static function(array $entry) use ($ref, &$done): array {
        $rows = $ref($entry);
        if (!$done && !empty($rows)) {
            $done = true;
            $first = $rows[0];
            $sale = molavi_domain_number((string) ($first['Sale Price'] ?? ''));
            $first['Sale Price'] = $sale > 0 ? (string) ($sale + 1) : '1';
            $rows[0] = $first;
        }
        return $rows;
    };
}

add_action('rest_api_init', static function(): void {
    register_rest_route('molavi-workflow/v1', '/parity-harness/run', ['methods' => 'GET', 'permission_callback' => 'molavi_runtime_permission',
        'callback' => static function($request) {
            $mode = (string) ($request->get_param('mode') ?? 'reference');
            if (!in_array($mode, ['reference', 'empty', 'mutated'], true)) {
                return new WP_Error('invalid_parity_mode', 'Unknown parity mode', ['status' => 400]);
            }
            try {
                $corpus = molavi_domain_parity_corpus();
                $extract = $mode === 'empty' ? molavi_domain_parity_empty_extractor()
                    : ($mode === 'mutated' ? molavi_domain_parity_mutated_extractor()
                    : molavi_domain_parity_reference_extractor());
                $report = molavi_domain_parity_run($corpus, $extract);
                return ['ok' => true, 'mode' => $mode,
                    'corpus' => ['version' => $corpus['version'] ?? 0, 'captured_at' => $corpus['captured_at'] ?? null, 'entries' => count($corpus['entries'] ?? [])],
                    'report' => $report];
            } catch (MolaviWorkflowError $e) {
                return new WP_Error($e->getMessage(), 'Parity harness failed', ['status' => $e->status]);
            } catch (Throwable $e) {
                return new WP_Error('parity_harness_failed', 'Parity harness failed', ['status' => 503]);
            }
        }]);
});
