<?php
/** Plugin Name: Molavi Native Domain Message Conflicts */
declare(strict_types=1);
defined('ABSPATH') || exit;

// Message-conflict system, slice 1 — detect + rank + record.
// Deterministic only: no model calls, no router use. The model judges,
// never decides; the judge plug-in point is molavi_domain_conflict_judge_stub()
// below, which slice 2 wires to the routed verdict.
//
// Scope of this slice, per the design note
// (conflict-system-design-2026-11-30.md §§(b),(c),(e),(f)):
//   - detect a conflict from two offer readings of the same product,
//   - rank the evidence (§(c) order),
//   - decide auto-settle vs fail-closed against the §(c) bar,
//   - record the conflict + one autopilot_log row (gate 'conflict').
// It writes NO price field anywhere. An 'auto_settled' row records the
// DECISION that every bar condition held; the sheet / evidence write that
// executes it is slice 2. Note molavi_domain_verify_price() currently
// allows only method manual|market, so method 'auto' needs a deliberate
// allow-list change in slice 2 before that write can happen.
// The conflict system is the coordinator/aggregator over auto99 Rules 1-3
// (price adopt, case resolve, basis default) — it does NOT re-implement
// them; it reads their shared contract table (auto99_overrides) as a gate
// and records conflicts in the one table + one report shape.
// Detection wiring (2026-12-01): molavi_domain_conflict_detect_new()
// scans Products/Offers fresh from Sheets inside the autopilot tick,
// immediately before molavi_domain_conflict_tick(), and records a new
// reading that disagrees with a confirmed price as an open conflict.
// Detection never settles and never writes a price: when decide()
// returns auto_settle, the row is recorded OPEN with skip
// 'awaiting_settle' so the conflict tick (next step in the same
// autopilot tick) re-decides and executes it under the master gate —
// recording it auto_settled here would claim a settlement no price
// write backs, and the tick only executes open rows.

// Plausible-margin band (auto99 Rule 3): a margin inside [0.12, 0.60] is
// plausible; outside it the price basis (or the prices) cannot be trusted.
const MOLAVI_CONFLICT_MARGIN_LOW = 0.12;
const MOLAVI_CONFLICT_MARGIN_HIGH = 0.60;
// A link check only counts as fresh evidence within 24h of the decision.
const MOLAVI_CONFLICT_LINK_CHECK_FRESH_SECONDS = 86400;
// Per-unit prices are compared with a half-toman epsilon (prices are
// integer toman; a pack division can leave a fractional remainder).
const MOLAVI_CONFLICT_UNIT_EPSILON = 0.5;

// ------------------------------------------------------------------ judge stub

// Slice-2 plug-in point: the model judgment interface. Deterministic rules
// decide; the judge is advisory only. Returns 'unavailable' until slice 2
// wires it to the routed verdict (verdict_generate-style, never the
// unverified decide/generate_choice path).
function molavi_domain_conflict_judge_stub(array $evidence): string {
    return 'unavailable';
}

// ------------------------------------------------------------------ identity

function molavi_domain_conflict_normalise_text(string $value): string {
    $value=function_exists('molavi_domain_identity_text')
        ?molavi_domain_identity_text($value):$value;
    $value=trim(preg_replace('/\s+/u',' ',$value));
    return function_exists('mb_strtolower')?mb_strtolower($value,'UTF-8'):strtolower($value);
}

// Product identity for grouping two readings: brand + product + variant +
// size + pack. Two readings with different identity keys are different
// products and never a conflict with each other. Reuses the existing
// molavi_domain_name_key() / molavi_domain_measure_key() /
// molavi_domain_pack_count() helpers when loaded; falls back to plain
// normalisation so the pure decision logic stays testable standalone.
function molavi_domain_conflict_identity(array $reading): array {
    $name=(string)($reading['product_name']??$reading['name']??'');
    $brand=(string)($reading['brand']??'');
    $variant=(string)($reading['variant']??'');
    $packaging=(string)($reading['packaging']??'');
    $pack=(int)($reading['pack_count']??0);
    if(function_exists('molavi_domain_name_key')){
        $product=molavi_domain_name_key($name);
        $brandKey=$brand!==''?molavi_domain_name_key($brand):'';
        $variantKey=$variant!==''?molavi_domain_name_key($variant):'';
    }else{
        $product=molavi_domain_conflict_normalise_text($name);
        $brandKey=$brand!==''?molavi_domain_conflict_normalise_text($brand):'';
        $variantKey=$variant!==''?molavi_domain_conflict_normalise_text($variant):'';
    }
    if(function_exists('molavi_domain_measure_key')){
        $volume=molavi_domain_measure_key((string)($reading['volume']??''),$name,'volume');
        $weight=molavi_domain_measure_key((string)($reading['weight']??''),$name,'weight');
    }else{
        $volume=molavi_domain_conflict_normalise_text((string)($reading['volume']??''));
        $weight=molavi_domain_conflict_normalise_text((string)($reading['weight']??''));
    }
    if($pack<=0&&function_exists('molavi_domain_pack_count'))
        $pack=molavi_domain_pack_count($packaging,$name);
    $size=trim($volume.'/'.$weight,'/');
    $key=molavi_domain_json([$brandKey,$product,$variantKey,$size,(string)$pack]);
    return ['key'=>$key,'brand'=>$brandKey,'product'=>$product,'variant'=>$variantKey,
        'size'=>$size,'pack'=>$pack];
}

// ------------------------------------------------------------------ basis math

// Per-unit price of a reading on its stated basis, or null when the basis
// is unknown (''), the pack is unknown for a pack price, or the price is
// not positive. Basis '' is never guessed here — the caller resolves it
// through the margin check first.
function molavi_domain_conflict_per_unit(?int $price,string $basis,int $pack): ?float {
    if($price===null||$price<=0)return null;
    if($basis==='unit')return (float)$price;
    if($basis==='package')return $pack>0?$price/$pack:null;
    return null;
}

// Implied margins of one ambiguous price against a regular price, on each
// consistent basis: as a per-unit price vs the regular price, and as a
// per-pack price vs the regular price scaled to the pack. Null when there
// is no regular price to check against (no margin evidence either way).
function molavi_domain_conflict_basis_margins(int $price,int $pack,?int $regularPrice): array {
    if($regularPrice===null||$regularPrice<=0||$price<=0)
        return ['unit'=>null,'package'=>null];
    $unit=($regularPrice-$price)/$regularPrice;
    $package=$pack>0?(($regularPrice*$pack)-$price)/($regularPrice*$pack):null;
    return ['unit'=>$unit,'package'=>$package];
}

function molavi_domain_conflict_margin_plausible(?float $margin): bool {
    return $margin!==null&&$margin>=MOLAVI_CONFLICT_MARGIN_LOW
        &&$margin<=MOLAVI_CONFLICT_MARGIN_HIGH;
}

// Does this text state out-of-stock? A supplier message means available
// unless it says otherwise (standing rule), so only explicit markers count.
function molavi_domain_conflict_out_of_stock(string $text): bool {
    $text=molavi_domain_conflict_normalise_text($text);
    if($text==='')return false;
    foreach(['ناموجود','موجود نیست','موجود نمی','تمام شد','اتمام موجودی','out of stock'] as $marker){
        if(str_contains($text,$marker))return true;
    }
    return false;
}

// ------------------------------------------------------------------ evidence ranking

// Rank the evidence per design §(c), highest first:
//   1 fresh live re-read of the original post (link check, ≤24h)
//   2 owner-confirmed price + its evidence (revision match)
//   3 kept reference match within 5% / market-agreement 'agree'
//   4 market quotes (median, pack-matched)
//   5 model judgment — advisory only; the stub reports 'unavailable' in
//     slice 1, so it always ranks last and never decides.
function molavi_domain_conflict_rank_evidence(array $evidence,float $now): array {
    $ranked=[];
    $check=$evidence['link_check']??null;
    if(is_array($check)&&($check['checked_at']??null)!==null){
        $checked=(int)$check['checked_at'];
        $fresh=$checked<=$now&&($now-$checked)<=MOLAVI_CONFLICT_LINK_CHECK_FRESH_SECONDS;
        $ranked[]=['rank'=>1,'type'=>'link_check',
            'ref'=>(string)($check['url']??$check['offer_id']??''),
            'fresh'=>$fresh,'outcome'=>(string)($check['outcome']??'')];
    }
    if(!empty($evidence['confirmed_evidence'])){
        $ranked[]=['rank'=>2,'type'=>'owner_confirmed',
            'ref'=>(string)(($evidence['confirmed_evidence']['method']??'').':'.($evidence['confirmed_evidence']['verified_at']??''))];
    }
    if(!empty($evidence['kept_match'])){
        $ranked[]=['rank'=>3,'type'=>'kept_match',
            'ref'=>(string)($evidence['kept_match']['reference_id']??$evidence['kept_match']['match_ref']??'')];
    }
    if(!empty($evidence['market_agreement'])){
        $ranked[]=['rank'=>3,'type'=>'market_agreement',
            'ref'=>(string)($evidence['market_agreement']['quote_url']??$evidence['market_agreement']['market_ref']??'')];
    }
    foreach((array)($evidence['market_quotes']??[]) as $quote){
        $ranked[]=['rank'=>4,'type'=>'market_quote',
            'ref'=>(string)($quote['url']??$quote['quote_url']??'')];
    }
    $ranked[]=['rank'=>5,'type'=>'model_judgment',
        'ref'=>molavi_domain_conflict_judge_stub($evidence)];
    return $ranked;
}

// ------------------------------------------------------------------ auto99 override gate

// Shared auto99 contract helpers, guarded so the merge can consolidate
// them with the rule slices. The overrides table is created idempotently
// by the schema (and by molavi_domain_conflict_ensure_tables); on an
// install that predates it the gate reads as "no override" rather than
// failing — fail-closed is preserved because an absent table cannot hide
// a recorded rejection once the table exists.
if(!function_exists('molavi_domain_auto99_overridden')){
    function molavi_domain_auto99_overridden(SQLite3 $db,string $productId,string $rule,string $value): bool {
        $table=molavi_domain_row($db,"SELECT name FROM sqlite_master WHERE type='table' AND name='auto99_overrides'");
        if(!$table)return false;
        return molavi_domain_row($db,'SELECT 1 FROM auto99_overrides WHERE product_id=? AND rule=? AND rejected_value=?',
            [$productId,$rule,$value])!==null;
    }
}
if(!function_exists('molavi_domain_auto99_record_override')){
    function molavi_domain_auto99_record_override(SQLite3 $db,string $productId,string $rule,string $value,string $actor,float $now): void {
        molavi_domain_sql($db,'INSERT OR IGNORE INTO auto99_overrides (product_id,rule,rejected_value,actor,decided_at) VALUES (?,?,?,?,?)',
            [$productId,$rule,$value,$actor,$now]);
    }
}

// A conflict may not auto-settle to a price the owner already rejected for
// this product — whether the rejection was recorded against the conflict
// kind itself or against the auto99 rules it aggregates ('case_resolve'
// for Rule 2, 'price_adopt' for Rule 1).
function molavi_domain_conflict_has_override(SQLite3 $db,string $productId,string $kind,int $price): bool {
    foreach(array_unique([$kind,'case_resolve','price_adopt']) as $rule){
        if(molavi_domain_auto99_overridden($db,$productId,$rule,(string)$price))return true;
    }
    return false;
}

// ------------------------------------------------------------------ tables

function molavi_domain_conflict_ensure_tables(SQLite3 $db): void {
    molavi_domain_sql($db,"CREATE TABLE IF NOT EXISTS message_conflicts (
        conflict_id TEXT PRIMARY KEY, product_id TEXT, product_name TEXT,
        kind TEXT NOT NULL,
        detected_price INTEGER, confirmed_price INTEGER,
        detected_offer_id TEXT, detected_message_id TEXT,
        confirmed_offer_id TEXT, confirmed_message_id TEXT,
        basis TEXT NOT NULL DEFAULT '', pack_count INTEGER,
        link_check_ref TEXT, market_ref TEXT, match_ref TEXT,
        state TEXT NOT NULL DEFAULT 'open', decided_by TEXT, decided_at REAL,
        decision_id INTEGER, reversal TEXT,
        created_at REAL NOT NULL, resolved_at REAL, note TEXT NOT NULL DEFAULT '')");
    molavi_domain_sql($db,'CREATE INDEX IF NOT EXISTS message_conflicts_product ON message_conflicts(product_id, state)');
    molavi_domain_sql($db,'CREATE INDEX IF NOT EXISTS message_conflicts_state ON message_conflicts(state, created_at)');
    molavi_domain_sql($db,"CREATE TABLE IF NOT EXISTS message_conflict_events (
        id TEXT PRIMARY KEY, conflict_id TEXT NOT NULL, product_id TEXT NOT NULL,
        kind TEXT NOT NULL, old_price INTEGER, new_price INTEGER,
        code TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
        occurred_at REAL NOT NULL)");
    molavi_domain_sql($db,'CREATE INDEX IF NOT EXISTS message_conflict_events_recent ON message_conflict_events(occurred_at)');
    molavi_domain_sql($db,'CREATE INDEX IF NOT EXISTS message_conflict_events_product ON message_conflict_events(product_id, occurred_at)');
    molavi_domain_sql($db,"CREATE TABLE IF NOT EXISTS conflict_digest_watches (
        id INTEGER PRIMARY KEY, digest_date TEXT NOT NULL UNIQUE,
        watched_at REAL NOT NULL, auto_settled INTEGER NOT NULL DEFAULT 0,
        open_count INTEGER NOT NULL DEFAULT 0, settings_version TEXT NOT NULL DEFAULT '',
        note TEXT NOT NULL DEFAULT '')");
    molavi_domain_sql($db,"CREATE TABLE IF NOT EXISTS auto99_overrides (
        product_id TEXT NOT NULL, rule TEXT NOT NULL, rejected_value TEXT NOT NULL,
        actor TEXT NOT NULL, decided_at REAL NOT NULL,
        PRIMARY KEY(product_id, rule, rejected_value))");
}

// ------------------------------------------------------------------ decision

// Pure decision over two readings of one product. $detected / $confirmed
// readings: product_id, product_name, brand, variant, volume, weight,
// packaging, pack_count, price (int toman), basis ('unit'|'package'|''),
// offer_id, message_id, revision, available (bool, default true),
// live_text (string). $context: now (float), tolerance (float, default
// 0.05 — callers pass molavi_autopilot_settings()['conflict_tolerance']),
// regular_price (?int), link_check (?array supplier_link_checks row),
// confirmed_evidence (?array verified_at/method), kept_match, 
// market_agreement, market_quotes, overridden (bool), duplicate_product
// (bool), source_deleted (bool), case_id (string).
//
// Outcomes: 'no_conflict' (same price after basis conversion — nothing is
// recorded), 'auto_settle' (every §(c) bar condition held — the DECISION
// is recorded; slice 2 executes the price write), 'ledger_only' (the
// confirmed price stands: within tolerance, or the live post confirms the
// confirmed price), 'open' (fail-closed, with the exact skip_reason).
function molavi_domain_conflict_decide(array $detected,array $confirmed,array $context=[]): array {
    $now=(float)($context['now']??microtime(true));
    $tolerance=(float)($context['tolerance']??0.05);
    $regular=isset($context['regular_price'])?(int)$context['regular_price']:null;
    $productId=(string)($detected['product_id']??$confirmed['product_id']??'');
    $productName=(string)($detected['product_name']??$confirmed['product_name']??'');
    $detectedPrice=(int)($detected['price']??0);
    $confirmedPrice=(int)($confirmed['price']??0);
    $detectedPack=(int)($detected['pack_count']??0);
    $confirmedPack=(int)($confirmed['pack_count']??0);
    $detectedBasis=(string)($detected['basis']??'');
    $confirmedBasis=(string)($confirmed['basis']??'');
    $linkCheck=is_array($context['link_check']??null)?$context['link_check']:null;
    $evidence=[
        'link_check'=>$linkCheck,
        'confirmed_evidence'=>$context['confirmed_evidence']??null,
        'kept_match'=>$context['kept_match']??null,
        'market_agreement'=>$context['market_agreement']??null,
        'market_quotes'=>$context['market_quotes']??[],
    ];
    $rank=molavi_domain_conflict_rank_evidence($evidence,$now);
    $base=['product_id'=>$productId,'product_name'=>$productName,
        'detected_price'=>$detectedPrice,'confirmed_price'=>$confirmedPrice,
        'evidence_rank'=>$rank,'tolerance'=>$tolerance];
    $openNoteSuffix='';
    $open=function(string $kind,string $skip,string $note,array $extra=[] )use($base,&$openNoteSuffix): array {
        return array_merge($base,['conflict'=>true,'kind'=>$kind,'outcome'=>'open',
            'skip_reason'=>$skip,'basis'=>'','note'=>$note.($openNoteSuffix!==''?' '.$openNoteSuffix:'')],$extra);
    };
    // Broken prices cannot be decided at all.
    if($detectedPrice<=0||$confirmedPrice<=0)
        return $open('price_detected_vs_confirmed','invalid_price',
            'A reading has no positive price; nothing can be compared.');
    // Ambiguous product link (duplicate names) blocks every auto decision.
    if(!empty($context['duplicate_product']))
        return $open($detectedPack!==$confirmedPack&&$detectedPack>0&&$confirmedPack>0?'pack_changed':'price_detected_vs_confirmed',
            'ambiguous_product','Product name matches more than one product; owner must pick the product first.');
    // A deleted source post can never auto-settle: the price cannot be
    // verified against the original post.
    if(!empty($context['source_deleted'])||($linkCheck!==null&&($linkCheck['reason_code']??'')==='post_not_found')){
        $kind=$detectedPrice!==$confirmedPrice?'price_detected_vs_confirmed':'source_deleted_vs_live';
        return $open($kind,'deleted_post','Source post deleted (post_not_found); the price cannot be verified — owner decision.');
    }
    // Availability: a live text stating out-of-stock, or either reading
    // marked unavailable, makes this an availability conflict, never a
    // price adoption.
    $liveText=(string)($linkCheck['live_text']??'');
    if(molavi_domain_conflict_out_of_stock($liveText)
        ||molavi_domain_conflict_out_of_stock((string)($detected['live_text']??''))
        ||($detected['available']??true)===false||($confirmed['available']??true)===false)
        return $open('availability_conflict','out_of_stock',
            'Live text or a reading states out-of-stock; the price is not adopted.');
    // Pack change: never compare raw prices across packs. Re-derive
    // per-unit; owner decision unless per-unit matches within tolerance.
    $packChanged=$detectedPack>0&&$confirmedPack>0&&$detectedPack!==$confirmedPack;
    if($packChanged){
        $puD=molavi_domain_conflict_per_unit($detectedPrice,$detectedBasis,$detectedPack);
        $puC=molavi_domain_conflict_per_unit($confirmedPrice,$confirmedBasis,$confirmedPack);
        if($puD===null||$puC===null)
            return $open('pack_changed','basis_ambiguous',
                'Pack changed '.$confirmedPack.'→'.$detectedPack.' but a basis is unknown, so per-unit cannot be derived.');
        $ratio=abs($puD-$puC)/max($puC,1);
        if($ratio<=$tolerance)
            return $base+['conflict'=>true,'kind'=>'pack_changed','outcome'=>'ledger_only',
                'skip_reason'=>'within_tolerance','basis'=>$detectedBasis,
                'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'change_ratio'=>$ratio,
                'note'=>'Pack changed '.$confirmedPack.'→'.$detectedPack.'; per-unit matches within tolerance, confirmed price stands.'];
        return $open('pack_changed','pack_changed',
            'Pack changed '.$confirmedPack.'→'.$detectedPack.'; per-unit '.$puD.' vs '.$puC.' differs beyond tolerance — owner decision.');
    }
    // Basis resolution (auto99 Rule 3, aggregated): an unknown basis is
    // inferred from the margins against the regular price. Both margins
    // plausible, or neither, means the basis cannot be disambiguated.
    $basisNote='';
    $effectiveDetectedBasis=$detectedBasis;
    $effectiveConfirmedBasis=$confirmedBasis;
    if($detectedBasis===''||$confirmedBasis===''){
        $margins=molavi_domain_conflict_basis_margins($detectedPrice,max($detectedPack,$confirmedPack,1),$regular);
        $unitOk=molavi_domain_conflict_margin_plausible($margins['unit']);
        $packOk=molavi_domain_conflict_margin_plausible($margins['package']);
        if($regular===null||$regular<=0){
            $effectiveDetectedBasis=$effectiveDetectedBasis===''?'unit':$effectiveDetectedBasis;
            $effectiveConfirmedBasis=$effectiveConfirmedBasis===''?'unit':$effectiveConfirmedBasis;
            $basisNote='Basis defaulted to per-unit; no regular price, so no margin evidence.';
        }elseif($unitOk&&$packOk){
            return $open('basis_unit_vs_pack','basis_ambiguous',
                'Both unit and pack margins are plausible; the basis cannot be disambiguated.');
        }elseif($unitOk){
            $effectiveDetectedBasis=$effectiveDetectedBasis===''?'unit':$effectiveDetectedBasis;
            $effectiveConfirmedBasis=$effectiveConfirmedBasis===''?'unit':$effectiveConfirmedBasis;
            $basisNote='Basis inferred per-unit: unit margin '.round((float)$margins['unit'],3).' plausible, pack margin not.';
        }elseif($packOk){
            $effectiveDetectedBasis=$effectiveDetectedBasis===''?'package':$effectiveDetectedBasis;
            $effectiveConfirmedBasis=$effectiveConfirmedBasis===''?'package':$effectiveConfirmedBasis;
            $basisNote='Basis inferred per-pack: pack margin '.round((float)$margins['package'],3).' plausible, unit margin not.';
        }else{
            return $open('basis_unit_vs_pack','basis_ambiguous',
                'Neither unit nor pack margin is plausible; the prices themselves are broken.');
        }
    }
    $openNoteSuffix=$basisNote;
    $basisMismatch=$effectiveDetectedBasis!==''&&$effectiveConfirmedBasis!==''&&$effectiveDetectedBasis!==$effectiveConfirmedBasis;
    $kind=$basisMismatch?'basis_unit_vs_pack':'price_detected_vs_confirmed';
    // Per-unit comparison: the same price after basis conversion is no
    // conflict at all — nothing is recorded.
    $puD=molavi_domain_conflict_per_unit($detectedPrice,$effectiveDetectedBasis,max($detectedPack,$confirmedPack,1));
    $puC=molavi_domain_conflict_per_unit($confirmedPrice,$effectiveConfirmedBasis,max($detectedPack,$confirmedPack,1));
    if($puD!==null&&$puC!==null&&abs($puD-$puC)<=MOLAVI_CONFLICT_UNIT_EPSILON)
        return $base+['conflict'=>false,'kind'=>null,'outcome'=>'no_conflict',
            'skip_reason'=>null,'basis'=>$effectiveDetectedBasis,
            'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'change_ratio'=>0.0,
            'note'=>'Same price after basis conversion ('.$puD.' per unit); no conflict.'.($basisNote!==''?' '.$basisNote:'')];
    if($puD===null||$puC===null){
        // Basis known but pack unknown: fall back to the raw prices when
        // the bases agree; otherwise the comparison itself is ambiguous.
        if(!$basisMismatch&&$detectedPrice===$confirmedPrice)
            return $base+['conflict'=>false,'kind'=>null,'outcome'=>'no_conflict',
                'skip_reason'=>null,'basis'=>$effectiveDetectedBasis,
                'per_unit_detected'=>null,'per_unit_confirmed'=>null,'change_ratio'=>0.0,
                'note'=>'Same raw price on the same basis; no conflict.'];
        if($basisMismatch)
            return $open('basis_unit_vs_pack','basis_ambiguous',
                'Bases differ and the pack is unknown, so per-unit cannot be derived.');
        $puD=(float)$detectedPrice;$puC=(float)$confirmedPrice;
    }
    $ratio=abs($puD-$puC)/max($puC,1);
    // Tolerance is the ledger-only line, not an auto-settle: within it the
    // confirmed price stands and the drift is only recorded.
    if($ratio<=$tolerance)
        return $base+['conflict'=>true,'kind'=>$kind,'outcome'=>'ledger_only',
            'skip_reason'=>'within_tolerance','basis'=>$effectiveDetectedBasis,
            'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'change_ratio'=>$ratio,
            'note'=>'Difference '.round($ratio*100,2).'% is within the '.$tolerance.' tolerance; confirmed price stands (ledger-only).'.($basisNote!==''?' '.$basisNote:'')];
    if($basisMismatch)
        return $open('basis_unit_vs_pack','basis_mismatch',
            'Bases differ (unit vs pack) and the per-unit prices disagree; the basis must be settled first.', ['change_ratio'=>$ratio,'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'basis'=>$effectiveDetectedBasis]);
    // Owner override always wins.
    if(!empty($context['overridden']))
        return $open($kind,'owner_override','Owner previously rejected '.$detectedPrice.' for this product and rule; it is never re-adopted.', ['change_ratio'=>$ratio,'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'basis'=>$effectiveDetectedBasis]);
    // --- Auto-settle bar (§(c)): ALL of these must hold. ---
    if($linkCheck===null)
        return $open($kind,'no_link_check','No link-check row for this product; the live post has not been re-read.', ['change_ratio'=>$ratio,'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'basis'=>$effectiveDetectedBasis]);
    if(($linkCheck['outcome']??'')==='uncheckable')
        return $open($kind,'uncheckable','Link check is uncheckable ('.(string)($linkCheck['reason_code']??'').'); the live post cannot be verified.', ['change_ratio'=>$ratio,'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'basis'=>$effectiveDetectedBasis]);
    $checkedAt=(int)($linkCheck['checked_at']??0);
    if($checkedAt<=0||$checkedAt>$now||($now-$checkedAt)>MOLAVI_CONFLICT_LINK_CHECK_FRESH_SECONDS)
        return $open($kind,'stale_check','Link check is stale (>24h) or has no checked_at; a fresh re-read is required.', ['change_ratio'=>$ratio,'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'basis'=>$effectiveDetectedBasis]);
    if(trim((string)($linkCheck['route']??''))==='')
        return $open($kind,'no_route','Link check has no route; the live post was not actually re-read.', ['change_ratio'=>$ratio,'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'basis'=>$effectiveDetectedBasis]);
    if(trim($liveText)==='')
        return $open($kind,'no_live_text','Link check has no live_text; the live post text was not captured.', ['change_ratio'=>$ratio,'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'basis'=>$effectiveDetectedBasis]);
    if(molavi_domain_conflict_out_of_stock($liveText))
        return $open('availability_conflict','out_of_stock','Live text states out-of-stock; the price is not adopted.', ['change_ratio'=>$ratio,'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'basis'=>$effectiveDetectedBasis]);
    $currentRevision=(string)($context['current_revision']??$detected['revision']??'');
    if($currentRevision!==''&&(string)($linkCheck['source_revision']??'')!==$currentRevision)
        return $open($kind,'revision_mismatch','Link-check revision '.(string)($linkCheck['source_revision']??'').' does not match current offer revision '.$currentRevision.'; re-check first.', ['change_ratio'=>$ratio,'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'basis'=>$effectiveDetectedBasis]);
    $livePrice=(int)($linkCheck['live_price']??0);
    $livePu=molavi_domain_conflict_per_unit($livePrice,$effectiveDetectedBasis,max($detectedPack,$confirmedPack,1));
    $livePu=$livePu??(float)$livePrice;
    $liveMatchesDetected=$livePrice>0&&abs($livePu-$puD)<=MOLAVI_CONFLICT_UNIT_EPSILON;
    $liveMatchesConfirmed=$livePrice>0&&abs($livePu-$puC)<=MOLAVI_CONFLICT_UNIT_EPSILON;
    if(!$liveMatchesDetected&&!$liveMatchesConfirmed)
        return $open($kind,'third_price',
            'Live price '.$livePrice.' equals neither detected '.$detectedPrice.' nor confirmed '.$confirmedPrice.' — a third price; settle neither (new price_changed conflict).',
            ['change_ratio'=>$ratio,'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'basis'=>$effectiveDetectedBasis]);
    if($liveMatchesConfirmed&&!$liveMatchesDetected)
        return $base+['conflict'=>true,'kind'=>$kind,'outcome'=>'ledger_only',
            'skip_reason'=>'live_confirms_confirmed','basis'=>$effectiveDetectedBasis,
            'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'change_ratio'=>$ratio,
            'note'=>'Live post shows the confirmed price; the detected price was a mis-read. Confirmed price stands.'];
    // The confirmed price's evidence must not be newer than the live check:
    // a newer owner confirmation beats an older re-read.
    $confirmedEvidence=is_array($context['confirmed_evidence']??null)?$context['confirmed_evidence']:null;
    if($confirmedEvidence!==null&&isset($confirmedEvidence['verified_at'])){
        $verifiedAt=function_exists('molavi_domain_timestamp')
            ?molavi_domain_timestamp($confirmedEvidence['verified_at'])
            :((strtotime((string)$confirmedEvidence['verified_at'])?:null));
        if($verifiedAt!==null&&$verifiedAt>$checkedAt)
            return $open($kind,'evidence_newer','Confirmed-price evidence ('.(string)$confirmedEvidence['verified_at'].') is newer than the live check; the confirmation stands.', ['change_ratio'=>$ratio,'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'basis'=>$effectiveDetectedBasis]);
    }
    // Every bar condition held: record the auto-settle DECISION. Slice 2
    // executes the sheet + evidence write from this decision.
    $reversal=molavi_domain_json([
        'prior_confirmed_price'=>$confirmedPrice,
        'confirmed_offer_id'=>(string)($confirmed['offer_id']??''),
        'confirmed_message_id'=>(string)($confirmed['message_id']??''),
        'confirmed_revision'=>(string)($confirmed['revision']??''),
        'settled_price'=>$detectedPrice,
        'settled_revision'=>(string)($detected['revision']??''),
        'settled_offer_id'=>(string)($detected['offer_id']??''),
        'resolution'=>'auto_settle',
        'confirmed_evidence_ref'=>$confirmedEvidence!==null
            ?(string)(($confirmedEvidence['method']??'').':'.($confirmedEvidence['verified_at']??'')):'',
        'how'=>'Restore the prior confirmed price via the sheet Previous Sale Price and re-verify it; add an auto99_overrides row so it is never re-adopted.',
    ]);
    return $base+['conflict'=>true,'kind'=>$kind,'outcome'=>'auto_settle',
        'skip_reason'=>null,'basis'=>$effectiveDetectedBasis,
        'per_unit_detected'=>$puD,'per_unit_confirmed'=>$puC,'change_ratio'=>$ratio,
        'reversal'=>$reversal,
        'note'=>'Fresh link check (≤24h) shows the live post at the detected price, revision matches, pack/basis identical, no override, no third price. Decision recorded; price write is slice 2.'.($basisNote!==''?' '.$basisNote:'')];
}

// ------------------------------------------------------------------ recording

// Deterministic conflict id: the same product + kind + offer revisions
// re-detected is the same conflict, so a re-run updates the row instead
// of duplicating it.
function molavi_domain_conflict_id(array $detected,array $confirmed,string $kind): string {
    return 'mc-'.substr(molavi_domain_hash([
        'product_id'=>(string)($detected['product_id']??$confirmed['product_id']??''),
        'kind'=>$kind,
        'detected_offer_id'=>(string)($detected['offer_id']??''),
        'detected_revision'=>(string)($detected['revision']??''),
        'confirmed_offer_id'=>(string)($confirmed['offer_id']??''),
        'confirmed_revision'=>(string)($confirmed['revision']??''),
    ]),0,32);
}

// Record a decision: one message_conflicts row (upsert by conflict_id),
// one append-only message_conflict_events row, and one autopilot_log row
// (gate 'conflict', rule_id = conflict kind, inputs_json = full evidence,
// verdict 'pending' until the async judge runs). Writes NO price field.
// $provenance is 'test' in the harness; live callers pass 'live'.
// Returns ['recorded'=>bool, 'conflict_id'=>?string, 'decision_id'=>?int,
// 'event_id'=>?string, 'state'=>?string].
function molavi_domain_conflict_record(SQLite3 $db,array $decision,array $detected,array $confirmed,array $context,float $now,string $provenance='test'): array {
    if(($decision['outcome']??'')==='no_conflict'||empty($decision['conflict']))
        return ['recorded'=>false,'conflict_id'=>null,'decision_id'=>null,'event_id'=>null,'state'=>null];
    molavi_domain_conflict_ensure_tables($db);
    // autopilot_log lives behind molavi_domain_autopilot_ensure_tables();
    // create it only when this install predates it.
    if(function_exists('molavi_domain_autopilot_ensure_tables')){
        $hasLog=molavi_domain_row($db,"SELECT name FROM sqlite_master WHERE type='table' AND name='autopilot_log'");
        if(!$hasLog)molavi_domain_autopilot_ensure_tables();
    }
    $kind=(string)($decision['kind']??'price_detected_vs_confirmed');
    $outcome=(string)($decision['outcome']??'open');
    $conflictId=molavi_domain_conflict_id($detected,$confirmed,$kind);
    $productId=(string)($decision['product_id']??'');
    $state=$outcome==='auto_settle'?'auto_settled':'open';
    $linkCheck=is_array($context['link_check']??null)?$context['link_check']:null;
    $inputs=[
        'decision'=>$decision,
        'detected'=>$detected,
        'confirmed'=>$confirmed,
        'link_check_ref'=>$linkCheck!==null?(string)($linkCheck['url']??$linkCheck['offer_id']??''):null,
        'market_ref'=>(string)($context['market_ref']??($context['market_agreement']['quote_url']??'')),
        'match_ref'=>(string)($context['match_ref']??($context['kept_match']['reference_id']??'')),
        'tolerance'=>$decision['tolerance']??0.05,
        'settings_version'=>(string)($context['settings_version']??''),
        'skip_reason'=>$decision['skip_reason']??null,
        'note'=>$decision['note']??'',
    ];
    $action=$outcome;
    $result=$outcome==='auto_settle'?'would_settle_to_detected'
        :($outcome==='ledger_only'?'confirmed_stands'
        :'fail_closed:'.(string)($decision['skip_reason']??'open'));
    $confidence=$outcome==='auto_settle'?1.0:($outcome==='ledger_only'?0.9:null);
    $decisionId=molavi_domain_autopilot_log($db,$kind,'conflict',$productId,
        (string)($context['case_id']??''),$inputs,$confidence,$action,$result,$now,$provenance);
    $reversal=$outcome==='auto_settle'?(string)($decision['reversal']??''):'';
    $decidedBy=$outcome==='auto_settle'?'system:conflict':'';
    molavi_domain_sql($db,'INSERT INTO message_conflicts
        (conflict_id,product_id,product_name,kind,detected_price,confirmed_price,
        detected_offer_id,detected_message_id,confirmed_offer_id,confirmed_message_id,
        basis,pack_count,link_check_ref,market_ref,match_ref,state,decided_by,decided_at,
        decision_id,reversal,created_at,resolved_at,note)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ON CONFLICT(conflict_id) DO UPDATE SET
        product_name=excluded.product_name,detected_price=excluded.detected_price,
        confirmed_price=excluded.confirmed_price,basis=excluded.basis,
        pack_count=excluded.pack_count,link_check_ref=excluded.link_check_ref,
        market_ref=excluded.market_ref,match_ref=excluded.match_ref,state=excluded.state,
        decided_by=excluded.decided_by,decided_at=excluded.decided_at,
        decision_id=excluded.decision_id,reversal=excluded.reversal,
        resolved_at=excluded.resolved_at,note=excluded.note',
        [$conflictId,$productId,(string)($decision['product_name']??''),
        $kind,(int)($decision['detected_price']??0),(int)($decision['confirmed_price']??0),
        (string)($detected['offer_id']??''),(string)($detected['message_id']??''),
        (string)($confirmed['offer_id']??''),(string)($confirmed['message_id']??''),
        (string)($decision['basis']??''),max((int)($detected['pack_count']??0),(int)($confirmed['pack_count']??0)),
        $inputs['link_check_ref'],$inputs['market_ref'],$inputs['match_ref'],
        $state,$decidedBy,$outcome==='auto_settle'?$now:null,
        $decisionId,$reversal,$now,$outcome==='auto_settle'?$now:null,
        (string)($decision['note']??'').($decision['skip_reason']??''?' [skip: '.(string)$decision['skip_reason'].']':'')]);
    $eventId='mce-'.bin2hex(random_bytes(12));
    molavi_domain_sql($db,'INSERT INTO message_conflict_events
        (id,conflict_id,product_id,kind,old_price,new_price,code,url,occurred_at)
        VALUES (?,?,?,?,?,?,?,?,?)',
        [$eventId,$conflictId,$productId,$kind,
        (int)($decision['confirmed_price']??0),(int)($decision['detected_price']??0),
        $outcome==='auto_settle'?'auto_settle':(string)($decision['skip_reason']??$outcome),
        $inputs['link_check_ref']??'',$now]);
    return ['recorded'=>true,'conflict_id'=>$conflictId,'decision_id'=>$decisionId,
        'event_id'=>$eventId,'state'=>$state];
}

function molavi_domain_conflict_get(SQLite3 $db,string $conflictId): ?array {
    return molavi_domain_row($db,'SELECT * FROM message_conflicts WHERE conflict_id=?',[$conflictId]);
}

function molavi_domain_conflict_open(SQLite3 $db,?string $productId=null,int $limit=50): array {
    if($productId!==null&&$productId!=='')
        return molavi_domain_rows($db,"SELECT * FROM message_conflicts WHERE state='open' AND product_id=? ORDER BY created_at ASC, conflict_id ASC LIMIT ?",[$productId,max(1,$limit)]);
    return molavi_domain_rows($db,"SELECT * FROM message_conflicts WHERE state='open' ORDER BY created_at ASC, conflict_id ASC LIMIT ?",[max(1,$limit)]);
}

// ------------------------------------------------------------------ digest watch

// One row per digest date that watched the conflict evidence, mirroring
// autopilot_digest_watches. A re-run of the same digest replaces its row,
// so the "new since last digest" window advances exactly once. Do NOT
// reuse the risk watch row — the two windows would advance each other.
function molavi_domain_conflict_record_digest_watch(SQLite3 $db,string $digestDate,int $autoSettled,
    int $openCount,string $settingsVersion,string $note,float $now): int {
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$digestDate);
    if(!$date||$date->format('Y-m-d')!==$digestDate||$autoSettled<0||$openCount<0)
        molavi_domain_fail('invalid_body',400);
    return (int)molavi_domain_sql($db,'INSERT OR REPLACE INTO conflict_digest_watches
        (digest_date,watched_at,auto_settled,open_count,settings_version,note)
        VALUES (?,?,?,?,?,?)',
        [$digestDate,$now,$autoSettled,$openCount,$settingsVersion,$note])['last_id'];
}

function molavi_domain_conflict_digest_watches(SQLite3 $db,int $limit=10): array {
    return molavi_domain_rows($db,'SELECT * FROM conflict_digest_watches ORDER BY digest_date DESC, id DESC LIMIT ?',[max(1,$limit)]);
}

// ------------------------------------------------------------------ slice 2: settle execution
//
// Slice 2 executes what slice 1 only decided. The coordinator over
// auto99 Rules 1-3: it reuses their shared write path (the accepted-price
// apply pattern — molavi_domain_sheet_fields('Products', …) with Sale
// Price + Previous Sale Price, projection re-read + confirmed — as in
// molavi_domain_published_review_project), molavi_domain_verify_price()
// (method 'auto', actor 'system:conflict'), and the existing publish
// queue (molavi_domain_queue('publish', …)). It writes NO parallel sheet
// writer, touches NO router/Groq/match_digest/auto99-rule code.
// Deterministic rules decide; the judge (§ judge below) only advises.

// ------------------------------------------------------------------ helpers

function molavi_domain_conflict_iso(float $now): string {
    return gmdate('Y-m-d\TH:i:s+00:00',(int)$now);
}

// Deterministic 64-hex command id for the verify_price idempotency
// table: the same scope + conflict + price + revision always hashes to
// the same command, so a retry resumes instead of double-writing, and a
// mismatched product/revision is rejected exactly as verify_price does.
function molavi_domain_conflict_command_id(string $scope,string $conflictId,int $price,string $revision): string {
    return hash('sha256',$scope.'|'.$conflictId.'|'.$price.'|'.$revision);
}

function molavi_domain_conflict_ensure_log(SQLite3 $db): void {
    if(function_exists('molavi_domain_autopilot_ensure_tables')){
        $has=molavi_domain_row($db,"SELECT name FROM sqlite_master WHERE type='table' AND name='autopilot_log'");
        if(!$has)molavi_domain_autopilot_ensure_tables();
    }
}

function molavi_domain_conflict_event(SQLite3 $db,string $conflictId,string $productId,string $kind,
    int $oldPrice,int $newPrice,string $code,string $url,float $now): string {
    $eventId='mce-'.bin2hex(random_bytes(12));
    molavi_domain_sql($db,'INSERT INTO message_conflict_events
        (id,conflict_id,product_id,kind,old_price,new_price,code,url,occurred_at)
        VALUES (?,?,?,?,?,?,?,?,?)',
        [$eventId,$conflictId,$productId,$kind,$oldPrice,$newPrice,$code,$url,$now]);
    return $eventId;
}

function molavi_domain_conflict_reversal(array $row): array {
    $raw=(string)($row['reversal']??'');
    if($raw==='')return [];
    try{$decoded=molavi_domain_decode($raw,[]);}catch(Throwable $e){return [];}
    return is_array($decoded)?$decoded:[];
}

// Block a value under the conflict kind AND both auto99 rules it
// aggregates, so neither the conflict coordinator nor a Rule 1/2 tick
// ever re-adopts it. A different value may still be adopted.
function molavi_domain_conflict_block_value(SQLite3 $db,string $productId,string $kind,
    int $price,string $actor,float $now): void {
    foreach(array_unique([$kind,'case_resolve','price_adopt']) as $rule)
        molavi_domain_auto99_record_override($db,$productId,$rule,(string)$price,$actor,$now);
}

// A conflict that was recorded 'auto_settled' but fails the bar when its
// execution is attempted goes back to 'open' with the exact skip reason,
// so the dashboard never claims a settle that never happened.
function molavi_domain_conflict_reopen(SQLite3 $db,array $row,array $decision,float $now): void {
    $skip=(string)($decision['skip_reason']??'open');
    $note=(string)($row['note']??'').' Execute re-check failed: '.(string)($decision['note']??'').' [skip: '.$skip.']';
    molavi_domain_sql($db,'UPDATE message_conflicts SET state=?,decided_by=?,decided_at=?,resolved_at=?,note=? WHERE conflict_id=?',
        ['open','',null,null,$note,(string)$row['conflict_id']]);
    molavi_domain_conflict_event($db,(string)$row['conflict_id'],(string)($row['product_id']??''),
        (string)($row['kind']??''),(int)($row['confirmed_price']??0),(int)($row['detected_price']??0),
        $skip,(string)($row['link_check_ref']??''),$now);
}

// ------------------------------------------------------------------ judge

// Slice-2 judge: the model judgment interface, advisory ONLY — never the
// deciding factor (standing rule: deterministic rules decide, models
// verify/advise). Calls the EXISTING verdict path only:
// molavi_domain_gemini_generate() POSTs /pipeline/verdict
// (catalog/gemini.py verdict_generate(), the autopilot judge — the same
// call molavi_domain_autopilot_run_verdicts() makes). It does NOT use
// router.request() api='decide' / 'generate_choice' / task 'match'
// (zero callers, /v1beta/decisions endpoint unverified), does NOT touch
// google_quota.py, does NOT wire Groq (not in repo). If the verdict
// endpoint is unreachable or returns no verdict, this returns
// 'unavailable' and the caller falls back to deterministic rules /
// fail-closed — never blocks, never guesses. Never throws.
// Returns ['verdict'=>'ok'|'flag'|'unavailable','reason'=>string].
// The verdict is recorded as evidence in the settle log row's
// inputs_json only — it never changes whether a case settles.
function molavi_domain_conflict_judge(array $evidence,array $decision=[]): array {
    if(!function_exists('molavi_domain_gemini_generate'))
        return ['verdict'=>'unavailable','reason'=>'verdict endpoint not wired in this runtime'];
    $linkCheck=is_array($evidence['link_check']??null)?$evidence['link_check']:null;
    $lines=[];
    $lines[]='Product: '.(string)($decision['product_name']??'').' ('.(string)($decision['product_id']??'').')';
    $lines[]='Conflict kind: '.(string)($decision['kind']??'');
    $lines[]='Detected price: '.(string)($decision['detected_price']??'');
    $lines[]='Confirmed price: '.(string)($decision['confirmed_price']??'');
    $lines[]='Change ratio: '.(string)($decision['change_ratio']??'');
    $lines[]='Basis: '.(string)($decision['basis']??'');
    $lines[]='Deterministic outcome: '.(string)($decision['outcome']??'');
    if($linkCheck!==null){
        $lines[]='Link check outcome: '.(string)($linkCheck['outcome']??'');
        $lines[]='Link check live price: '.(string)($linkCheck['live_price']??'');
        $lines[]='Link check revision: '.(string)($linkCheck['source_revision']??'');
        $lines[]='Link check route: '.(string)($linkCheck['route']??'');
    }else{
        $lines[]='Link check: none';
    }
    $prompt="You are a second-opinion checker for an automated grocery-publish system. "
        ."A deterministic rule made the decision below. Judge ONLY whether the evidence supports it. "
        ."Do not invent prices or facts. Reply with JSON only, in this shape: "
        ."{\"verdict\":\"ok\",\"reason\":\"...\"}. Use verdict \"ok\" when the evidence supports the decision, "
        ."and \"flag\" when something looks wrong (for example prices that do not agree, or evidence missing). "
        ."Write the reason in correct, standard Persian, one short sentence.\n\n"
        .implode("\n",$lines);
    try{$out=molavi_domain_gemini_generate($prompt);}
    catch(Throwable $e){return ['verdict'=>'unavailable','reason'=>'verdict call failed'];}
    if(!is_array($out)||!in_array($out['verdict']??'',['ok','flag'],true))
        return ['verdict'=>'unavailable','reason'=>'verdict endpoint returned no verdict'];
    $reason=(string)($out['reason']??'');
    if(function_exists('mb_substr'))$reason=mb_substr($reason,0,500);
    return ['verdict'=>$out['verdict'],'reason'=>$reason];
}

// ------------------------------------------------------------------ sheet write

// Current sheet Sale Price for one product, or found=false. Read-only.
function molavi_domain_conflict_sheet_state(string $productId): array {
    if(!function_exists('molavi_domain_sheets'))return ['found'=>false,'sale_price'=>null];
    $tables=molavi_domain_sheets(['Products'],true);
    foreach(molavi_domain_records($tables['Products']??[]) as $record){
        if((string)($record['Product ID']??'')===$productId)
            return ['found'=>true,'sale_price'=>(int)molavi_domain_number($record['Sale Price']??'')];
    }
    return ['found'=>false,'sale_price'=>null];
}

// The shared settle write for Sale Price: the accepted-price apply
// pattern (molavi_domain_published_review_project) — molavi_domain_sheet_fields
// on the Products row with Sale Price + Previous Sale Price (+ Price
// Changed At), then re-read the projection and confirm it. When the sheet
// already shows the new price nothing is written (idempotent). Fails
// 'product_not_in_sheet' / 'product_projection_unconfirmed' instead of
// writing a price that cannot be confirmed.
function molavi_domain_conflict_apply_sheet_price(string $productId,int $newPrice,string $nowIso): array {
    if(!function_exists('molavi_domain_sheets')||!function_exists('molavi_domain_sheet_fields'))
        molavi_domain_fail('sheet_unavailable',503);
    $tables=molavi_domain_sheets(['Products'],true);
    $rows=$tables['Products']??[];
    if(!$rows)molavi_domain_fail('sheet_unavailable',503);
    $headers=array_map('strval',$rows[0]);
    $records=molavi_domain_records($rows);
    $index=null;
    foreach($records as $i=>$record)
        if((string)($record['Product ID']??'')===$productId){$index=$i;break;}
    if($index===null)molavi_domain_fail('product_not_in_sheet',404);
    $current=(int)molavi_domain_number($records[$index]['Sale Price']??'');
    $sheetRow=$index+2;
    if($current===$newPrice)
        return ['written'=>false,'idempotent'=>true,'row'=>$sheetRow,'previous_price'=>$current,'sale_price'=>$newPrice];
    $values=['Sale Price'=>$newPrice,'Price Changed At'=>$nowIso];
    if($current>0)$values['Previous Sale Price']=$current;
    molavi_domain_sheet_fields('Products',$sheetRow,$headers,$values);
    $fresh=molavi_domain_records(molavi_domain_sheets(['Products'],true)['Products']??[]);
    $check=null;
    foreach($fresh as $record)
        if((string)($record['Product ID']??'')===$productId){$check=$record;break;}
    if($check===null||(int)molavi_domain_number($check['Sale Price']??'')!==$newPrice)
        molavi_domain_fail('product_projection_unconfirmed',503);
    return ['written'=>true,'idempotent'=>false,'row'=>$sheetRow,'previous_price'=>$current,'sale_price'=>$newPrice];
}

// Settle-side link-check receipt. The existing
// molavi_domain_supplier_link_check_confirm() only covers outcome
// 'unchanged' (owner manual confirm); a settle consumes a 'changed'
// check, so this updates the row directly with the same idempotency
// rule: the same verified_at confirms twice; a different verified_at
// after confirmation fails. Returns ['confirmed'=>bool,…]; no row at
// all returns confirmed=false instead of failing — the caller already
// passed the deterministic bar, which required a check row, so a
// missing row here means the row vanished mid-settle and the confirm
// is simply skipped, not faked.
function molavi_domain_conflict_confirm_link_check(SQLite3 $db,string $productId,string $verifiedAtIso,int $now): array {
    $row=molavi_domain_row($db,'SELECT * FROM supplier_link_checks WHERE product_id=?',[$productId]);
    if(!$row)return ['confirmed'=>false,'reason'=>'no_link_check'];
    if($row['confirmed_at']!==null){
        if((string)($row['confirmed_verified_at']??'')===$verifiedAtIso)
            return ['confirmed'=>true,'idempotent'=>true];
        molavi_domain_fail('link_check_already_confirmed',409);
    }
    molavi_domain_sql($db,'UPDATE supplier_link_checks SET confirmed_at=?,confirmed_verified_at=? WHERE product_id=?',
        [$now,$verifiedAtIso,$productId]);
    if(function_exists('molavi_domain_supplier_link_check_record_event')){
        molavi_domain_supplier_link_check_record_event($db,$row,'confirmed',
            (string)($row['stored_sale_price']??''),null,$verifiedAtIso,$now);
    }else{
        molavi_domain_sql($db,'INSERT INTO supplier_link_check_events
            (id,product_id,offer_id,title,kind,old_price,live_price,code,url,occurred_at)
            VALUES (?,?,?,?,?,?,?,?,?,?)',
            [bin2hex(random_bytes(16)),$productId,(string)($row['offer_id']??''),(string)($row['title']??''),
            'confirmed',(string)($row['stored_sale_price']??''),null,$verifiedAtIso,(string)($row['url']??''),$now]);
    }
    return ['confirmed'=>true,'idempotent'=>false];
}

// The shared price-apply step for settle / owner-accept / reversal, in
// this order so a rejected verification never reaches the sheet and a
// half-finished apply resumes instead of double-writing:
//   1. molavi_domain_verify_price() — idempotent on $commandId, rejects
//      out-of-order stamps and mismatched command/product/revision.
//   2. Sheet Sale Price (+ Previous) via molavi_domain_conflict_apply_sheet_price().
//   3. Publish job via the existing molavi_domain_queue('publish', …)
//      with a deterministic key per conflict+scope (INSERT OR IGNORE).
function molavi_domain_conflict_apply_price(SQLite3 $db,string $conflictId,string $productId,
    string $revision,int $newPrice,string $method,string $actor,string $note,
    string $nowIso,string $commandId,string $jobKey,float $now): array {
    if(!function_exists('molavi_domain_verify_price'))molavi_domain_fail('verify_unavailable',503);
    $verification=molavi_domain_verify_price($productId,$revision,$actor,$note,$nowIso,$commandId,$method);
    $sheet=molavi_domain_conflict_apply_sheet_price($productId,$newPrice,$nowIso);
    $job=molavi_domain_queue('publish',$jobKey,
        ['conflict_id'=>$conflictId,'product_id'=>$productId,'source_revision'=>$revision,'price'=>$newPrice]);
    return ['verified_at'=>$verification['verified_at'],
        'verify_idempotent'=>(bool)($verification['idempotent']??false),
        'sheet'=>$sheet,'publish_job'=>$job];
}

// ------------------------------------------------------------------ execute settle

// Execute a recorded auto-settle decision: sheet price + Previous,
// verification evidence (method 'auto', actor 'system:conflict'),
// publish job, link-check confirm, close as auto_settled with
// decision_id → autopilot_log and the reversal note.
// $detected / $confirmed are the same readings passed to
// molavi_domain_conflict_decide(); $context the same context (now,
// link_check, current_revision, …). The deterministic bar is RE-RUN
// here at execution time — a stale revision, a newly recorded override,
// or a third price fails closed and re-opens the conflict instead of
// executing. The judge is consulted for its advisory verdict only;
// its answer is recorded in the log row's inputs_json and never changes
// the outcome. Every write is idempotent: a second call with the same
// arguments returns idempotent=true and writes nothing twice.
// CALLING CONVENTION: pass a handle from molavi_domain_read(), NOT one
// inside molavi_domain_tx() — the apply step calls
// molavi_domain_verify_price() and molavi_domain_queue(), which open
// their own transactions, and nesting those inside an outer tx would
// lock the store.
// Returns ['executed'=>bool,'idempotent'=>bool,'conflict_id'=>…,
// 'code'=>skip reason when not executed, …]. Throws MolaviWorkflowError
// only for missing conflict / failed sheet projection / failed verify.
function molavi_domain_conflict_execute_settle(SQLite3 $db,string $conflictId,array $detected,
    array $confirmed,array $context,float $now,string $provenance='test'): array {
    molavi_domain_conflict_ensure_tables($db);
    molavi_domain_conflict_ensure_log($db);
    $row=molavi_domain_conflict_get($db,$conflictId);
    if(!$row)molavi_domain_fail('conflict_not_found',404);
    if((string)($row['state']??'')==='owner_resolved')
        return ['executed'=>false,'idempotent'=>false,'conflict_id'=>$conflictId,'code'=>'already_owner_resolved',
            'why'=>'The owner already resolved this conflict; an auto-settle must not overwrite it.'];
    $productId=(string)($row['product_id']??'');
    $kind=(string)($row['kind']??'price_detected_vs_confirmed');
    $detectedPrice=(int)($row['detected_price']??0);
    $confirmedPrice=(int)($row['confirmed_price']??0);
    $revision=(string)($detected['revision']??'');
    $commandId=molavi_domain_conflict_command_id('conflict-settle',$conflictId,$detectedPrice,$revision);
    $nowIso=molavi_domain_conflict_iso($now);
    // Already executed? Settle command + sheet already at the detected
    // price + publish job = a completed settle. A bare command row with
    // a stale sheet means a half-finished apply: fall through and resume
    // (verify_price returns idempotent, the sheet write proceeds).
    $command=molavi_domain_row($db,'SELECT * FROM supplier_price_verification_commands WHERE command_id=?',[$commandId]);
    if($command!==null){
        $sheetCheck=molavi_domain_conflict_sheet_state($productId);
        $job=molavi_domain_row($db,'SELECT id FROM jobs WHERE id=?',['publish:conflict-settle:'.$conflictId]);
        if(($sheetCheck['found']??false)&&$sheetCheck['sale_price']===$detectedPrice&&$job!==null)
            return ['executed'=>true,'idempotent'=>true,'conflict_id'=>$conflictId,'product_id'=>$productId,
                'price'=>$detectedPrice,'verified_at'=>$command['verified_at'],
                'publish_job'=>$job['id'],'decision_id'=>(int)($row['decision_id']??0)];
    }
    // Re-validate the deterministic bar at execution time.
    $decision=molavi_domain_conflict_decide($detected,$confirmed,$context);
    if(($decision['outcome']??'')!=='auto_settle'){
        molavi_domain_conflict_reopen($db,$row,$decision,$now);
        return ['executed'=>false,'idempotent'=>false,'conflict_id'=>$conflictId,'product_id'=>$productId,
            'code'=>(string)($decision['skip_reason']??'open'),'why'=>(string)($decision['note']??'')];
    }
    if(molavi_domain_conflict_has_override($db,$productId,$kind,$detectedPrice)){
        $blocked=$decision+['outcome'=>'open','skip_reason'=>'owner_override',
            'note'=>'Owner previously rejected '.$detectedPrice.' for this product and rule; it is never re-adopted.'];
        molavi_domain_conflict_reopen($db,$row,$blocked,$now);
        return ['executed'=>false,'idempotent'=>false,'conflict_id'=>$conflictId,'product_id'=>$productId,
            'code'=>'owner_override','why'=>$blocked['note']];
    }
    // Judge: advisory only, recorded as evidence in inputs_json.
    $judge=molavi_domain_conflict_judge([
        'link_check'=>$context['link_check']??null,
        'confirmed_evidence'=>$context['confirmed_evidence']??null,
        'kept_match'=>$context['kept_match']??null,
        'market_agreement'=>$context['market_agreement']??null,
        'market_quotes'=>$context['market_quotes']??[],
    ],$decision);
    $linkCheck=is_array($context['link_check']??null)?$context['link_check']:null;
    $note='Conflict auto-settlement: '.$confirmedPrice.' → '.$detectedPrice
        .' · conflict:'.$conflictId.' · '.(string)($linkCheck['url']??$linkCheck['offer_id']??'');
    $applied=molavi_domain_conflict_apply_price($db,$conflictId,$productId,$revision,
        $detectedPrice,'auto','system:conflict',$note,$nowIso,$commandId,'conflict-settle:'.$conflictId,$now);
    $confirm=['confirmed'=>false];
    if($linkCheck!==null)
        $confirm=molavi_domain_conflict_confirm_link_check($db,$productId,$applied['verified_at'],(int)$now);
    $inputs=['conflict_id'=>$conflictId,'decision'=>$decision,'judge'=>$judge,'detected'=>$detected,'confirmed'=>$confirmed,
        'link_check_ref'=>$linkCheck!==null?(string)($linkCheck['url']??$linkCheck['offer_id']??''):null,
        'command_id'=>$commandId,'applied'=>$applied,'link_check_confirmed'=>$confirm,
        'tolerance'=>$decision['tolerance']??0.05,
        'settings_version'=>(string)($context['settings_version']??''),
        'note'=>$decision['note']??''];
    $logId=molavi_domain_autopilot_log($db,$kind,'conflict',$productId,
        (string)($context['case_id']??''),$inputs,1.0,'auto_settle','settled_to_detected',$now,$provenance);
    if(in_array($judge['verdict'],['ok','flag'],true))
        molavi_domain_sql($db,'UPDATE autopilot_log SET verdict=?, verdict_reason=? WHERE id=?',
            [$judge['verdict'],(string)($judge['reason']??''),$logId]);
    $reversal=molavi_domain_conflict_reversal($row);
    // A settle executed from a row recorded 'open' (the tick path:
    // recorded open, then a fresh check landed) carries no reversal
    // yet — slice 1 builds one only for auto_settle decisions. Fill
    // the prior price + its refs from the row and the confirmed
    // reading, or the settle could never be reversed.
    if((int)($reversal['prior_confirmed_price']??0)<=0)$reversal['prior_confirmed_price']=$confirmedPrice;
    if(($reversal['confirmed_offer_id']??'')==='')$reversal['confirmed_offer_id']=(string)($row['confirmed_offer_id']??'');
    if(($reversal['confirmed_message_id']??'')==='')$reversal['confirmed_message_id']=(string)($row['confirmed_message_id']??'');
    if(($reversal['confirmed_revision']??'')==='')$reversal['confirmed_revision']=(string)($confirmed['revision']??'');
    $reversal['resolution']='auto_settle';
    $reversal['settled_price']=$detectedPrice;
    $reversal['settled_revision']=$revision;
    $reversal['settled_offer_id']=(string)($detected['offer_id']??'');
    molavi_domain_sql($db,'UPDATE message_conflicts SET state=?,decided_by=?,decided_at=?,decision_id=?,reversal=?,resolved_at=? WHERE conflict_id=?',
        ['auto_settled','system:conflict',$now,$logId,molavi_domain_json($reversal),$now,$conflictId]);
    molavi_domain_conflict_event($db,$conflictId,$productId,$kind,$confirmedPrice,$detectedPrice,
        'auto_settled',(string)($linkCheck['url']??''),$now);
    return ['executed'=>true,'idempotent'=>false,'conflict_id'=>$conflictId,'product_id'=>$productId,
        'price'=>$detectedPrice,'previous_price'=>$confirmedPrice,
        'verified_at'=>$applied['verified_at'],'publish_job'=>$applied['publish_job'],
        'link_check_confirmed'=>$confirm,'judge'=>$judge,'decision_id'=>$logId];
}

// ------------------------------------------------------------------ owner resolve

// Owner pick endpoints (one function, two choices), reusing the
// ai_confirmation_decisions + product_message_choices patterns:
//   'accept_detected' — accept the detected price: writes the decision
//     row (choice 'confirm', fields sale_price=detected, actor=owner),
//     verification evidence (method 'manual', actor=owner), the sheet
//     price via the shared apply path, and the publish job; closes the
//     conflict owner_resolved.
//   'keep_confirmed' — reject the detected price, keep the confirmed
//     price: writes the decision row (choice 'confirm', fields
//     sale_price=confirmed), closes owner_resolved with NO price change
//     and NO new evidence, and writes an auto99_overrides row for the
//     detected price so it is never re-adopted.
// The decision row is written directly in the ai_confirmation_decisions
// table with molavi_domain_ai_decide's deterministic decision_id scheme
// (hash of the payload); the case-flow molavi_domain_ai_decide() itself
// is not used because conflicts carry offer ids, not case signatures or
// an expected_decision_id. The product_message_choices row is written
// when $opts['woo_product_id'] is given (state 'used' — the pick
// consumes the message choice). Both choices are reversible via
// molavi_domain_conflict_reverse() (keep_confirmed has nothing to
// restore and reports that). Only an 'open' conflict can be resolved;
// returns ['resolved'=>false,'code'=>'not_open'] otherwise.
// $opts: detected/confirmed readings (required for accept — the
// revision is needed for the evidence write), case_id, woo_product_id,
// regular_price. CALLING CONVENTION: as execute_settle — pass a handle
// from molavi_domain_read(), not one inside molavi_domain_tx().
function molavi_domain_conflict_owner_resolve(SQLite3 $db,string $conflictId,string $choice,
    string $actor,float $now,string $provenance='test',array $opts=[]): array {
    if(!in_array($choice,['accept_detected','keep_confirmed'],true)||trim($actor)==='')
        molavi_domain_fail('invalid_body',400);
    molavi_domain_conflict_ensure_tables($db);
    molavi_domain_conflict_ensure_log($db);
    $row=molavi_domain_conflict_get($db,$conflictId);
    if(!$row)molavi_domain_fail('conflict_not_found',404);
    if((string)($row['state']??'')!=='open')
        return ['resolved'=>false,'conflict_id'=>$conflictId,'code'=>'not_open','state'=>(string)($row['state']??'')];
    $productId=(string)($row['product_id']??'');
    $kind=(string)($row['kind']??'price_detected_vs_confirmed');
    $detectedPrice=(int)($row['detected_price']??0);
    $confirmedPrice=(int)($row['confirmed_price']??0);
    $nowIso=molavi_domain_conflict_iso($now);
    $accept=$choice==='accept_detected';
    $price=$accept?$detectedPrice:$confirmedPrice;
    $offerId=$accept?(string)($row['detected_offer_id']??''):(string)($row['confirmed_offer_id']??'');
    $caseId=(string)($opts['case_id']??('conflict:'.$conflictId));
    $regular=isset($opts['regular_price'])?(int)$opts['regular_price']:null;
    $basis=(string)($row['basis']??'');
    $priceRole=in_array($basis,['unit','package'],true)?$basis:'unit';
    $fields=['sale_price'=>$price,'actual_price'=>$regular??'',
        'package_count'=>(int)($row['pack_count']??0),'min_qty'=>1,
        'price_role'=>$priceRole,'stock_status'=>'Available'];
    $decisionNote='Owner resolved message conflict '.$conflictId.': '
        .($accept?'accepted detected price '.$detectedPrice:'kept confirmed price '.$confirmedPrice).'.';
    $payload=['case_id'=>$caseId,'offer_id'=>$offerId,'choice'=>'confirm','fields'=>$fields,
        'actor_id'=>$actor,'note'=>$decisionNote];
    $decisionId=molavi_domain_hash($payload);
    $signature=molavi_domain_hash(['conflict_id'=>$conflictId,'choice'=>$choice,'price'=>$price,'offer_id'=>$offerId]);
    molavi_domain_sql($db,'INSERT OR IGNORE INTO ai_confirmation_decisions
        (decision_id,case_id,offer_id,signature,choice,fields_json,actor_id,note,created_at)
        VALUES (?,?,?,?,?,?,?,?,?)',
        [$decisionId,$caseId,$offerId,$signature,'confirm',molavi_domain_json($fields),$actor,$decisionNote,$now]);
    $wooId=(int)($opts['woo_product_id']??0);
    if($wooId>0)
        molavi_domain_sql($db,'INSERT OR REPLACE INTO product_message_choices
            (woo_product_id,offer_id,state,case_id,actor,decided_at) VALUES (?,?,?,?,?,?)',
            [$wooId,$offerId,'used',$caseId,$actor,$now]);
    $applied=null;
    if($accept){
        $detected=is_array($opts['detected']??null)?$opts['detected']:null;
        $confirmed=is_array($opts['confirmed']??null)?$opts['confirmed']:null;
        if($detected===null||(string)($detected['revision']??'')==='')molavi_domain_fail('readings_required',400);
        if($confirmed===null||(string)($confirmed['revision']??'')==='')molavi_domain_fail('readings_required',400);
        $revision=(string)$detected['revision'];
        $commandId=molavi_domain_conflict_command_id('conflict-owner-accept',$conflictId,$detectedPrice,$revision);
        $note='Owner accepted detected price '.$detectedPrice.' for conflict '.$conflictId.' · decision:'.$decisionId;
        $applied=molavi_domain_conflict_apply_price($db,$conflictId,$productId,$revision,
            $detectedPrice,'manual',$actor,$note,$nowIso,$commandId,'conflict-owner-accept:'.$conflictId,$now);
    }else{
        molavi_domain_conflict_block_value($db,$productId,$kind,$detectedPrice,$actor,$now);
    }
    $reversal=molavi_domain_conflict_reversal($row);
    // The reversal must carry the prior confirmed price + its revision
    // even when the conflict was recorded 'open' (slice 1 builds a
    // reversal only for auto_settle decisions): the confirmed reading
    // supplies them here.
    $confirmed=is_array($opts['confirmed']??null)?$opts['confirmed']:null;
    $reversal['prior_confirmed_price']=$confirmedPrice;
    $reversal['confirmed_offer_id']=(string)($row['confirmed_offer_id']??'');
    $reversal['confirmed_message_id']=(string)($row['confirmed_message_id']??'');
    $reversal['confirmed_revision']=$confirmed!==null?(string)($confirmed['revision']??''):'';
    $reversal['resolution']=$accept?'owner_accept':'owner_keep';
    $reversal['owner_decision_id']=$decisionId;
    if($accept){
        $reversal['settled_price']=$detectedPrice;
        $reversal['settled_revision']=(string)($detected['revision']??'');
        $reversal['settled_offer_id']=$offerId;
    }
    $inputs=['conflict_id'=>$conflictId,'choice'=>$choice,'price'=>$price,'decision_id'=>$decisionId,
        'case_id'=>$caseId,'woo_product_id'=>$wooId,'applied'=>$applied];
    $logId=molavi_domain_autopilot_log($db,$kind,'conflict',$productId,$caseId,$inputs,1.0,
        $accept?'owner_accept':'owner_keep',$accept?'accepted_detected':'kept_confirmed',$now,$provenance);
    molavi_domain_sql($db,'UPDATE message_conflicts SET state=?,decided_by=?,decided_at=?,decision_id=?,reversal=?,resolved_at=?,note=? WHERE conflict_id=?',
        ['owner_resolved',$actor,$now,$logId,molavi_domain_json($reversal),$now,
        (string)($row['note']??'').' Owner '.($accept?'accepted detected '.$detectedPrice:'kept confirmed '.$confirmedPrice).'.',$conflictId]);
    molavi_domain_conflict_event($db,$conflictId,$productId,$kind,$confirmedPrice,$detectedPrice,
        'owner_resolved',(string)($row['link_check_ref']??''),$now);
    return ['resolved'=>true,'choice'=>$choice,'conflict_id'=>$conflictId,'product_id'=>$productId,
        'price'=>$price,'decision_id'=>$decisionId,'log_id'=>$logId,
        'verified_at'=>$applied['verified_at']??null,'publish_job'=>$applied['publish_job']??null];
}

// ------------------------------------------------------------------ reversal

// Reverse a settle (auto_settled or owner accept): restore the prior
// confirmed price + its evidence via the shared apply path (method
// 'auto', actor 'system:conflict' — the system performs the undo; the
// requesting actor is recorded in the log row and note), queue the
// publish job, write auto99_overrides rows for the settled value so it
// is never re-adopted, and re-open the conflict. Idempotent: a second
// call with the same arguments returns reversed=true, idempotent=true
// and writes nothing twice. Resolves by conflict_id or by the
// autopilot_log decision_id. A keep_confirmed resolution changed no
// price and reports ['reversed'=>false,'reason'=>'nothing_to_restore'].
// Throws for a missing conflict or a reversal record without a prior
// price/revision. CALLING CONVENTION: as execute_settle — pass a handle
// from molavi_domain_read(), not one inside molavi_domain_tx().
function molavi_domain_conflict_reverse(SQLite3 $db,string $conflictOrDecisionId,string $actor,
    float $now,string $provenance='test',array $opts=[]): array {
    molavi_domain_conflict_ensure_tables($db);
    molavi_domain_conflict_ensure_log($db);
    $row=molavi_domain_conflict_get($db,$conflictOrDecisionId);
    if(!$row&&ctype_digit($conflictOrDecisionId))
        $row=molavi_domain_row($db,'SELECT * FROM message_conflicts WHERE decision_id=?',[(int)$conflictOrDecisionId]);
    if(!$row)molavi_domain_fail('conflict_not_found',404);
    $conflictId=(string)$row['conflict_id'];
    $productId=(string)($row['product_id']??'');
    $kind=(string)($row['kind']??'price_detected_vs_confirmed');
    $reversal=molavi_domain_conflict_reversal($row);
    if(($reversal['resolution']??'')==='owner_keep')
        return ['reversed'=>false,'idempotent'=>false,'conflict_id'=>$conflictId,'reason'=>'nothing_to_restore'];
    $priorPrice=(int)($reversal['prior_confirmed_price']??0);
    $confirmedRevision=(string)($reversal['confirmed_revision']??'');
    $settledPrice=(int)($reversal['settled_price']??($row['detected_price']??0));
    if($priorPrice<=0||$confirmedRevision==='')
        molavi_domain_fail('reversal_incomplete',409);
    $commandId=molavi_domain_conflict_command_id('conflict-reverse',$conflictId,$priorPrice,$confirmedRevision);
    $nowIso=molavi_domain_conflict_iso($now);
    $command=molavi_domain_row($db,'SELECT * FROM supplier_price_verification_commands WHERE command_id=?',[$commandId]);
    if($command!==null){
        $sheetCheck=molavi_domain_conflict_sheet_state($productId);
        $job=molavi_domain_row($db,'SELECT id FROM jobs WHERE id=?',['publish:conflict-reverse:'.$conflictId]);
        if(($sheetCheck['found']??false)&&$sheetCheck['sale_price']===$priorPrice&&$job!==null)
            return ['reversed'=>true,'idempotent'=>true,'conflict_id'=>$conflictId,'product_id'=>$productId,
                'price'=>$priorPrice,'verified_at'=>$command['verified_at'],
                'publish_job'=>$job['id'],'decision_id'=>(int)($row['decision_id']??0)];
    }
    $note='Conflict reversal: restore prior confirmed price '.$priorPrice
        .' · conflict:'.$conflictId.' · reversed by '.$actor;
    $applied=molavi_domain_conflict_apply_price($db,$conflictId,$productId,$confirmedRevision,
        $priorPrice,'auto','system:conflict',$note,$nowIso,$commandId,'conflict-reverse:'.$conflictId,$now);
    molavi_domain_conflict_block_value($db,$productId,$kind,$settledPrice,$actor,$now);
    $reversal['reversed_at']=$nowIso;
    $reversal['reversed_by']=$actor;
    $reversal['resolution']='reversed';
    $inputs=['conflict_id'=>$conflictId,'prior_price'=>$priorPrice,'settled_price'=>$settledPrice,
        'applied'=>$applied,'reversed_by'=>$actor];
    $logId=molavi_domain_autopilot_log($db,$kind,'conflict',$productId,
        (string)($opts['case_id']??''),$inputs,1.0,'reversed','restored_to_confirmed',$now,$provenance);
    molavi_domain_sql($db,'UPDATE message_conflicts SET state=?,decided_by=?,decided_at=?,decision_id=?,reversal=?,resolved_at=?,note=? WHERE conflict_id=?',
        ['open',$actor,$now,$logId,molavi_domain_json($reversal),null,
        (string)($row['note']??'').' Reversed to prior confirmed price '.$priorPrice.'; settled value blocked. [skip: reversed]',$conflictId]);
    molavi_domain_conflict_event($db,$conflictId,$productId,$kind,$settledPrice,$priorPrice,
        'reversed',(string)($row['link_check_ref']??''),$now);
    return ['reversed'=>true,'idempotent'=>false,'conflict_id'=>$conflictId,'product_id'=>$productId,
        'price'=>$priorPrice,'verified_at'=>$applied['verified_at'],'publish_job'=>$applied['publish_job'],
        'decision_id'=>$logId];
}

// ------------------------------------------------------------------ slice 3: digest + card + tick
//
// Slice 3 aggregates what slices 1-2 record: one dashboard/digest
// report (conflict_digest, exposed on the autopilot API GET the way
// risk_digest is), the per-card payload, and the tick that seeds a
// link check for a conflicted product and settles it when — and only
// when — a fresh check confirms the detected price. No per-conflict
// notification is produced anywhere here: the aggregated report is
// the surface; the product card is where the owner acts.
//
// Digest windows. The 09:25 Asia/Tehran daily digest is a Muse cron,
// NOT in-repo code: it reads GET /pipeline/autopilot field
// conflict_digest and, after composing, POSTs
// record_conflict_digest_watch (see molavi_domain_autopilot_api) so
// the next digest's "new" window advances. The watch advances ONLY
// the auto-settled section's window: a settled conflict must not be
// re-listed every morning. The unresolved/skipped sections are the
// LIVE open queue — they list every morning until the conflict is
// resolved, by design; a still-open conflict disappearing from the
// digest would hide work the owner still owes.
// The cron edit itself (a "Conflicts" section after "Changed matches",
// one line per entry, old→new in toman when present, auto-settled
// count with reversals noted) is outside this repo and is a
// parent-level follow-up, not part of this slice.

const MOLAVI_CONFLICT_DIGEST_LIMIT = 10;
const MOLAVI_CONFLICT_DIGEST_OPEN_CAP = 500;
const MOLAVI_CONFLICT_TICK_LIMIT = 20;

// Skip reasons that need an OWNER decision (the unresolved queue) vs
// reasons that mean "waiting on evidence / nothing for the owner to
// do" (the skipped section). Ledger-only rows (within_tolerance,
// live_confirms_confirmed) are recorded 'open' by slice 1 but need no
// owner action, so they belong to skipped, not to the owner queue. A
// row with no recorded reason at all is fail-visible: it goes to the
// owner queue, never to skipped.
const MOLAVI_CONFLICT_OWNER_ACTION_SKIPS = ['pack_changed','basis_ambiguous','basis_mismatch',
    'deleted_post','out_of_stock','third_price','ambiguous_product','invalid_price','reversed','master_off'];

function molavi_domain_conflict_skip_code(string $note): string {
    if(preg_match_all('/\[skip: ([^\]]+)\]/',$note,$m)&&!empty($m[1]))return (string)end($m[1]);
    return '';
}

function molavi_domain_conflict_is_owner_action(string $code): bool {
    if($code==='')return true;
    return in_array($code,MOLAVI_CONFLICT_OWNER_ACTION_SKIPS,true);
}

// One dashboard/digest entry (§(d) shape) from a message_conflicts row:
// product, kind, old→new price, change ratio, the fail-closed skip code
// + why, evidence refs, who/when decided, and the reversal record.
// The skip code is the last '[skip: …]' marker in the note (record()
// and reopen() both append it); the why is the note with those markers
// stripped. Slice 3 aggregates these — no per-conflict notification or
// card is produced in this slice.
function molavi_domain_conflict_entry(array $row): array {
    $detected=(int)($row['detected_price']??0);
    $confirmed=(int)($row['confirmed_price']??0);
    $ratio=$confirmed>0?abs($detected-$confirmed)/$confirmed:null;
    $note=(string)($row['note']??'');
    $code=molavi_domain_conflict_skip_code($note);
    $why=trim((string)preg_replace('/\s*\[skip: [^\]]+\]/','',$note));
    $state=(string)($row['state']??'');
    $action=$state==='auto_settled'?'auto_settle'
        :($state==='owner_resolved'?'owner_resolved'
        :($state==='open'?(molavi_domain_conflict_is_owner_action($code)?'owner_review':'awaiting_evidence'):'owner_review'));
    return ['conflict_id'=>(string)($row['conflict_id']??''),
        'product_id'=>(string)($row['product_id']??''),
        'product_name'=>(string)($row['product_name']??''),
        'kind'=>(string)($row['kind']??''),
        'state'=>$state,
        'old_price'=>$confirmed,'new_price'=>$detected,'change_ratio'=>$ratio,
        'code'=>$code,'action'=>$action,'why'=>$why,
        'evidence_refs'=>['link_check'=>(string)($row['link_check_ref']??''),
            'market'=>(string)($row['market_ref']??''),'match'=>(string)($row['match_ref']??'')],
        'decided_at'=>isset($row['decided_at'])&&$row['decided_at']!==null?(float)$row['decided_at']:null,
        'decided_by'=>(string)($row['decided_by']??''),
        'created_at'=>isset($row['created_at'])&&$row['created_at']!==null?(float)$row['created_at']:null,
        'reversal'=>(string)($row['reversal']??'')];
}

// Every conflict that stays 'open', oldest first, in the §(d) shape
// slice 3 aggregates (product_id, kind, old/new price, change_ratio,
// code, why, evidence_refs, decided_at, decided_by, reversal).
function molavi_domain_conflicts_unresolved(SQLite3 $db,int $limit=50): array {
    $rows=molavi_domain_rows($db,"SELECT * FROM message_conflicts WHERE state='open'
        ORDER BY created_at ASC, conflict_id ASC LIMIT ?",[max(1,$limit)]);
    return array_map('molavi_domain_conflict_entry',$rows);
}

// The settled side of the §(d) report: conflicts in $states (default
// auto_settled) decided at or after $since, oldest first. The digest
// advances its window by recording a conflict_digest_watches row (slice
// 1) — this read only reports what settled since the given stamp.
function molavi_domain_conflicts_auto_settled_since(SQLite3 $db,float $since,int $limit=50,
    array $states=['auto_settled']): array {
    $states=array_values(array_filter(array_map('strval',$states),static fn($s)=>$s!==''))?:['auto_settled'];
    $placeholders=implode(',',array_fill(0,count($states),'?'));
    $rows=molavi_domain_rows($db,"SELECT * FROM message_conflicts WHERE state IN ($placeholders)
        AND decided_at IS NOT NULL AND decided_at>=? ORDER BY decided_at ASC, conflict_id ASC LIMIT ?",
        [...$states,$since,max(1,$limit)]);
    return array_map('molavi_domain_conflict_entry',$rows);
}

// ------------------------------------------------------------------ digest

// The aggregated §(d) report. $since is a unix timestamp, or null to
// derive the window from the latest conflict_digest_watches row
// (watched_at); with neither, the window is unbounded (first digest
// ever). Returns ['since'=>?float, 'since_source'=>'param'|'watch'|
// 'none', 'last_digest_date'=>?string, 'count'=>int, 'total_new'=>int,
// 'omitted'=>int, 'limit'=>int, 'sections'=>[...], 'entries'=>[...]].
// Sections are present ONLY when their total_new is >0:
//   auto_settled — settled since $since (what was decided, why,
//     evidence, when, and the reversal that undoes it in one click);
//   unresolved — open conflicts that need an owner decision, ranked
//     by evidence order (a fresh link check first), then oldest first,
//     then highest value at stake (max(old,new) price);
//   skipped — open conflicts that are fail-closed on evidence (no
//     link check yet, stale check, revision mismatch, …) or ledger-only
//     (within tolerance, live post confirms the confirmed price), with
//     their reason codes — so "still waiting" is always explainable.
// Every open conflict appears in exactly one of unresolved/skipped.
// Top-level count/total_new/omitted sum the sections; entries is the
// flat list in section order, each carrying its 'section'.
function molavi_domain_conflict_digest(SQLite3 $db,?float $since=null,array $settings=[],
    int $limit=10,?float $now=null): array {
    molavi_domain_conflict_ensure_tables($db);
    $limit=max(1,$limit);
    $now=$now??microtime(true);
    $lastWatch=molavi_domain_row($db,'SELECT digest_date, watched_at FROM conflict_digest_watches
        ORDER BY watched_at DESC, id DESC LIMIT 1');
    $sinceSource='none';$effectiveSince=$since;
    if($since!==null) {
        $sinceSource='param';
    } elseif(is_array($lastWatch)&&isset($lastWatch['watched_at'])&&is_numeric($lastWatch['watched_at'])) {
        $effectiveSince=(float)$lastWatch['watched_at'];
        $sinceSource='watch';
    }
    $lastDigestDate=is_array($lastWatch)&&(string)($lastWatch['digest_date']??'')!==''
        ?(string)$lastWatch['digest_date']:null;
    $sections=[];$entries=[];
    // (1) Auto-settled since the last digest. Without a watch the
    // window is unbounded; recording the watch is what stops the same
    // rows re-listing every morning.
    $settledSince=$effectiveSince??0.0;
    $settledTotal=(int)(molavi_domain_row($db,"SELECT COUNT(*) c FROM message_conflicts
        WHERE state='auto_settled' AND decided_at IS NOT NULL AND decided_at>=?",
        [$settledSince])['c']??0);
    if($settledTotal>0) {
        $settled=molavi_domain_conflicts_auto_settled_since($db,$settledSince,$limit);
        foreach($settled as &$entry)$entry['section']='auto_settled';
        unset($entry);
        $sections['auto_settled']=['count'=>count($settled),'total_new'=>$settledTotal,
            'omitted'=>max(0,$settledTotal-count($settled)),'entries'=>$settled];
        array_push($entries,...$settled);
    }
    // (2)+(3) The live open queue, split by who can move it. Read
    // capped at MOLAVI_CONFLICT_DIGEST_OPEN_CAP rows — the digest is a
    // summary, and the cap is far above any real queue.
    $openRows=molavi_domain_rows($db,"SELECT * FROM message_conflicts WHERE state='open'
        ORDER BY created_at ASC, conflict_id ASC LIMIT ?",[MOLAVI_CONFLICT_DIGEST_OPEN_CAP]);
    $openTotal=(int)(molavi_domain_row($db,"SELECT COUNT(*) c FROM message_conflicts WHERE state='open'")['c']??0);
    if($openTotal>0) {
        $productIds=array_values(array_unique(array_filter(array_map(
            static fn($row)=>(string)($row['product_id']??''),$openRows),
            static fn($id)=>$id!=='')));
        $checks=[];
        if($productIds) {
            $ph=implode(',',array_fill(0,count($productIds),'?'));
            foreach(molavi_domain_rows($db,"SELECT product_id, checked_at, outcome FROM supplier_link_checks WHERE product_id IN ($ph)",$productIds) as $check)
                $checks[(string)($check['product_id']??'')]=$check;
        }
        $fresh=function(array $row)use($checks,$now): bool {
            $check=$checks[(string)($row['product_id']??'')]??null;
            if(!is_array($check)||($check['checked_at']??null)===null)return false;
            $checked=(int)$check['checked_at'];
            return $checked<=$now&&($now-$checked)<=MOLAVI_CONFLICT_LINK_CHECK_FRESH_SECONDS;
        };
        $openEntries=array_map('molavi_domain_conflict_entry',$openRows);
        $openById=[];
        foreach($openRows as $row)$openById[(string)($row['conflict_id']??'')]=$row;
        // Evidence order first (fresh link check), then oldest, then
        // highest value at stake — the §(d) ranking.
        usort($openEntries,static function(array $a,array $b)use($fresh,$openById): int {
            $rowA=$openById[(string)($a['conflict_id']??'')]??null;
            $rowB=$openById[(string)($b['conflict_id']??'')]??null;
            $freshCmp=(int)($rowB!==null&&$fresh($rowB))-(int)($rowA!==null&&$fresh($rowA));
            if($freshCmp!==0)return $freshCmp;
            $created=($a['created_at']??0.0)<=>( $b['created_at']??0.0);
            if($created!==0)return $created;
            $value=max((int)($b['old_price']??0),(int)($b['new_price']??0))
                <=>(max((int)($a['old_price']??0),(int)($a['new_price']??0)));
            if($value!==0)return $value;
            return strcmp((string)($a['conflict_id']??''),(string)($b['conflict_id']??''));
        });
        $unresolved=[];$skipped=[];
        foreach($openEntries as $entry) {
            if(molavi_domain_conflict_is_owner_action((string)($entry['code']??'')))$unresolved[]=$entry;
            else $skipped[]=$entry;
        }
        // The cap above reads the oldest rows first; section totals
        // count the rows read (oldest 500). A queue past the cap is
        // not expected; the remainder is still reported via omitted
        // below so the top-level omitted stays exact.
        foreach(['unresolved'=>$unresolved,'skipped'=>$skipped] as $name=>$list) {
            $total=count($list);
            if($total===0)continue;
            $kept=array_slice($list,0,$limit);
            foreach($kept as &$entry)$entry['section']=$name;
            unset($entry);
            $sections[$name]=['count'=>count($kept),'total_new'=>$total,
                'omitted'=>max(0,$total-count($kept)),'entries'=>$kept];
            array_push($entries,...$kept);
        }
        // Omitted must also cover rows beyond the read cap.
        $listedOpen=count($unresolved)+count($skipped);
        $capOmitted=max(0,$openTotal-$listedOpen);
        if($capOmitted>0) {
            // Attribute the cap remainder to the last non-empty open
            // section so the top-level omitted stays exact.
            $last=array_key_last($sections);
            if($last!==null&&in_array($last,['unresolved','skipped'],true))
                $sections[$last]['omitted']+=$capOmitted;
        }
    }
    $count=0;$totalNew=0;$omitted=0;
    foreach($sections as $section) {
        $count+=(int)($section['count']??0);
        $totalNew+=(int)($section['total_new']??0);
        $omitted+=(int)($section['omitted']??0);
    }
    return ['since'=>$effectiveSince,'since_source'=>$sinceSource,
        'last_digest_date'=>$lastDigestDate,'count'=>$count,'total_new'=>$totalNew,
        'omitted'=>$omitted,'limit'=>$limit,'sections'=>$sections,'entries'=>$entries];
}

// ------------------------------------------------------------------ per-card payload

// One open conflict as the product card shows it: the §(d) entry plus
// the two messages (ids + prices), the date, and whether the source
// post is live or deleted (from the link-check row when one exists).
// 'live' is only claimed when a check row says so; without a row the
// card says nothing about liveness rather than guessing.
function molavi_domain_conflict_card_entry(array $row,?array $checkRow): array {
    $entry=molavi_domain_conflict_entry($row);
    $entry['detected_message_id']=(string)($row['detected_message_id']??'');
    $entry['confirmed_message_id']=(string)($row['confirmed_message_id']??'');
    $entry['link_check_outcome']=$checkRow!==null?(string)($checkRow['outcome']??''):'';
    $entry['source_deleted']=$checkRow!==null&&(string)($checkRow['reason_code']??'')==='post_not_found';
    return $entry;
}

// Open conflicts for one product, card shape. Unique-match-only is
// enforced by the caller (molavi_domain_conflict_attach_cards) — this
// read itself never invents a link.
function molavi_domain_conflicts_for_product(SQLite3 $db,string $productId,int $limit=10): array {
    if($productId==='')return [];
    $rows=molavi_domain_rows($db,"SELECT * FROM message_conflicts WHERE state='open' AND product_id=?
        ORDER BY created_at ASC, conflict_id ASC LIMIT ?",[$productId,max(1,$limit)]);
    if(!$rows)return [];
    $check=function_exists('molavi_domain_supplier_link_check_row')
        ?molavi_domain_supplier_link_check_row($db,$productId)
        :molavi_domain_row($db,'SELECT * FROM supplier_link_checks WHERE product_id=?',[$productId]);
    return array_map(static fn($row)=>molavi_domain_conflict_card_entry($row,$check),$rows);
}

// Attach the open message conflicts to a product/case payload, in
// place, under 'message_conflicts' — only when the item's product_id
// matches exactly one product. $ambiguousProductIds are product_ids
// known to match more than one product (duplicate names in the
// Products sheet): those items get NO key at all, never a guessed
// link — fail closed, as slice 1 does. Ambiguity is also computed
// from the payload itself (the same product_id twice in $items), so a
// duplicated product_id inside one payload never gets a link either.
// Items with no open conflict get no key either: the card renders the
// line only when the key is present. On an install whose
// message_conflicts table does not exist yet, the payload is returned
// unchanged. Returns the payload with the key added where it applies.
function molavi_domain_conflict_attach_cards(array $items,SQLite3 $db,array $ambiguousProductIds=[]): array {
    if(!$items)return $items;
    $has=molavi_domain_row($db,"SELECT name FROM sqlite_master WHERE type='table' AND name='message_conflicts'");
    if(!$has)return $items;
    $counts=[];
    foreach($items as $item) {
        $id=(string)($item['product_id']??'');
        if($id!=='')$counts[$id]=($counts[$id]??0)+1;
    }
    $ambiguous=array_values(array_unique(array_merge(
        array_keys(array_filter($counts,static fn($n)=>$n>1)),
        array_values(array_filter(array_map('strval',$ambiguousProductIds),static fn($id)=>$id!=='')))));
    $byProduct=[];
    foreach(molavi_domain_rows($db,"SELECT * FROM message_conflicts WHERE state='open'
        ORDER BY created_at ASC, conflict_id ASC LIMIT ?",[MOLAVI_CONFLICT_DIGEST_OPEN_CAP]) as $row) {
        $id=(string)($row['product_id']??'');
        if($id==='')continue;
        $byProduct[$id][]=$row;
    }
    if(!$byProduct)return $items;
    $checkRows=[];
    $ids=array_values(array_unique(array_keys($byProduct)));
    $ph=implode(',',array_fill(0,count($ids),'?'));
    foreach(molavi_domain_rows($db,"SELECT * FROM supplier_link_checks WHERE product_id IN ($ph)",$ids) as $check)
        $checkRows[(string)($check['product_id']??'')]=$check;
    foreach($items as $index=>$item) {
        $id=(string)($item['product_id']??'');
        if($id===''||in_array($id,$ambiguous,true)||!isset($byProduct[$id]))continue;
        $items[$index]['message_conflicts']=array_map(
            static fn($row)=>molavi_domain_conflict_card_entry($row,$checkRows[$id]??null),
            $byProduct[$id]);
    }
    return $items;
}

// ------------------------------------------------------------------ detection scan
//
// Detection wiring: scan Products/Offers fresh from Sheets for a new
// reading that disagrees with a confirmed price, and record it.
// The scan is executor-agnostic — it reads the sheets, so it catches
// Railway batches, WP batches, re-extracts, and owner-confirm-derived
// rows alike. It is deliberately NOT hooked to the read path
// (molavi_domain_ai_review_cases runs on every workbench GET, and
// record() is NOT idempotent in side effects — every call appends an
// autopilot_log row and a message_conflict_events row), NOT to
// per-message import (called up to 3x per message in the retry loop;
// a later batch rollback would orphan the row), and NOT to the
// owner-confirm path (confirmation creates the confirmed side, it is
// not the arrival of a disagreeing reading).
//
// Per product the scan reconstructs:
//   detected — the current Products row + its Latest Offer ID Offers
//     row (Sale Price, Message ID, Source Post URL, Price Type,
//     Package Count);
//   confirmed — Products Previous Sale Price + the matching prior
//     Offers row (same product, price == Previous Sale Price, most
//     recent first, preferring one with a 'confirm' decision) +
//     the supplier_price_evidence row (its offer_id stores the PRODUCT
//     ID — never join it to Offers on that column) + the latest
//     ai_confirmation_decisions row for case 'ai:'.sha256(offer_id),
//     falling back to a match on offer_id (3 orphaned decisions carry
//     a case_id != sha256(offer_id)).
// Skipped, fail-closed: a fresh p_<hash> product_id (no confirmed
// price can exist yet), no evidence row (the g3 rule gate), no
// detected offer row, no detected/confirmed price, no prior offer
// row at the confirmed price, or a confirm decision whose fields
// sale_price contradicts the Previous Sale Price.
// The scan records when decide() says the new reading disagrees:
// different price beyond conflict_tolerance after converting both
// prices to the same per-unit basis first, different pack, or
// available vs out-of-stock. It ALSO records when there is no
// link-check row yet (decide() returns open/no_link_check — the
// conflict tick seeds a check and re-decides) and when the source is
// deleted (decide() returns open/deleted_post before any price
// comparison — recorded as open, never settled). Within-tolerance
// (ledger_only) IS recorded with state 'open', skip_reason
// 'within_tolerance' — "open" there means "confirmed stands", not
// "needs owner". A no_conflict decision records nothing.
//
// IDEMPOTENCY: before calling record(), the scan computes the
// conflict_id exactly as decide()/record() do
// (molavi_domain_conflict_id) and skips the product entirely when a
// row with that id already exists — the existing tick re-decides it.
// Without this guard the scan would re-append a log + event row per
// tick per conflict. Creation is capped separately from
// MOLAVI_CONFLICT_TICK_LIMIT (20 open rows/tick) by
// MOLAVI_CONFLICT_DETECT_LIMIT, or creation starves behind
// re-decision.
//
// KNOWN LIMITATION (not fixed in this slice): the same message
// re-extracted under a new run gets a new detected_offer_id/revision,
// hence a new conflict_id and a duplicate open row; the upsert never
// repairs offer/message ids, and the tick never auto-closes a
// superseded row.
// COVERAGE GAP (not chased in this slice): historical/staged
// re-extracts (defer_current_book / stage_for_review) never touch
// Products, so a Products-keyed scan will not see them. Hooking the
// read path to chase them was rejected — see above.

const MOLAVI_CONFLICT_DETECT_LIMIT = 20;

// Price Type vocabulary (see molavi-domain-price-scale.php): 'unit',
// 'single' and 'per_unit' are unit roles; 'package', 'pack' and
// 'carton' are package roles. decide() only understands
// 'unit'/'package'/'' — 'both' and anything else normalise to ''
// (ambiguous: decide() infers the basis from the margins instead).
function molavi_domain_conflict_normalise_price_type($value): string {
    $role=strtolower(trim((string)molavi_domain_py_value($value,'')));
    if(in_array($role,['unit','single','per_unit'],true))return 'unit';
    if(in_array($role,['package','pack','carton'],true))return 'package';
    return '';
}

// Positive price in toman, or 0. Tolerates the sheet's thousand
// separators and Persian digits via molavi_domain_number().
function molavi_domain_conflict_price($value): int {
    $raw=molavi_domain_py_value($value,null);
    if($raw===null||is_bool($raw))return 0;
    $number=function_exists('molavi_domain_number')
        ?molavi_domain_number($raw):(is_numeric($raw)?(float)$raw:0.0);
    return $number>0?(int)$number:0;
}

// An offer reading's price: Sale Price, falling back to Detected
// Price (the same fallback molavi_domain_ai_case() uses).
function molavi_domain_conflict_offer_price(array $offer): int {
    $price=molavi_domain_conflict_price($offer['Sale Price']??null);
    if($price>0)return $price;
    return molavi_domain_conflict_price($offer['Detected Price']??null);
}

// Pack count for a sheet row: the numeric Package Count, else parsed
// from Packaging (+ name) by molavi_domain_pack_count().
function molavi_domain_conflict_pack_count(array $row,string $name): int {
    $raw=molavi_domain_py_value($row['Package Count']??null,'');
    if(is_numeric($raw)&&(int)$raw>0)return (int)$raw;
    if(function_exists('molavi_domain_pack_count'))
        return molavi_domain_pack_count((string)molavi_domain_py_value($row['Packaging']??null,''),$name);
    return 0;
}

// Recency of an offer row for picking the prior offer: Message
// Timestamp, else Source Post Updated At, else Created At; 0 when
// none parses.
function molavi_domain_conflict_offer_time(array $offer): float {
    if(!function_exists('molavi_domain_timestamp'))return 0.0;
    foreach(['Message Timestamp','Source Post Updated At','Source Post Created At'] as $field){
        $stamp=molavi_domain_timestamp(molavi_domain_py_value($offer[$field]??null,''));
        if($stamp!==null)return $stamp;
    }
    return 0.0;
}

// Available unless the stock status explicitly says out-of-stock
// (standing rule: a supplier message means available unless it says
// otherwise).
function molavi_domain_conflict_available($value): bool {
    if(function_exists('molavi_domain_stock_status'))
        return molavi_domain_stock_status($value)!=='Out of Stock';
    $text=molavi_domain_conflict_normalise_text((string)molavi_domain_py_value($value,''));
    if($text==='')return true;
    foreach(['ناموجود','out of stock'] as $marker)
        if(str_contains($text,$marker))return false;
    return true;
}

// Latest confirmation decision for one offer: the row keyed by case
// 'ai:'.sha256(offer_id) first; a case_id row that names a different
// offer is a mis-keyed (orphaned) decision, not this offer's, so the
// lookup falls through to the match on offer_id itself.
function molavi_domain_conflict_latest_decision(SQLite3 $db,string $caseId,string $offerId): ?array {
    $row=molavi_domain_row($db,'SELECT * FROM ai_confirmation_decisions WHERE case_id=? ORDER BY created_at DESC, rowid DESC LIMIT 1',[$caseId]);
    if(is_array($row)&&(string)($row['offer_id']??'')===$offerId)return $row;
    return molavi_domain_row($db,'SELECT * FROM ai_confirmation_decisions WHERE offer_id=? ORDER BY created_at DESC, rowid DESC LIMIT 1',[$offerId]);
}

// One decide() reading from a Products record + its Offers row.
// The offer row supplies brand/variant/size/packaging/pack/basis/
// message; the Products record is the fallback for those fields and
// the source of product_id/product_name. $available/$liveText are the
// caller's: the detected reading carries the supplier message text
// (so decide() sees an out-of-stock message) and its stock status;
// the confirmed reading carries available=true and no live text.
function molavi_domain_conflict_detect_reading(array $record,array $offer,int $price,string $revision,bool $available,string $liveText): array {
    $name=(string)molavi_domain_py_value($record['Product Name']??null,'');
    $type=trim((string)molavi_domain_py_value($offer['Price Type']??null,''));
    if($type==='')$type=trim((string)molavi_domain_py_value($record['Price Type']??null,''));
    $field=static fn(string $offerField,string $recordField): string =>
        (string)molavi_domain_py_value($offer[$offerField]??null,
            molavi_domain_py_value($record[$recordField]??null,''));
    return ['product_id'=>trim((string)molavi_domain_py_value($record['Product ID']??null,'')),
        'product_name'=>$name,'brand'=>$field('Brand','Brand'),
        'variant'=>$field('Variation Type','Variation Type'),
        'volume'=>$field('Volume','Volume'),'weight'=>$field('Weight','Weight'),
        'packaging'=>$field('Packaging','Packaging'),
        'pack_count'=>molavi_domain_conflict_pack_count($offer,$name)
            ?:molavi_domain_conflict_pack_count($record,$name),
        'price'=>$price,'basis'=>molavi_domain_conflict_normalise_price_type($type),
        'offer_id'=>trim((string)molavi_domain_py_value($offer['Offer ID']??null,'')),
        'message_id'=>(string)molavi_domain_py_value($offer['Message ID']??null,''),
        'revision'=>$revision,'available'=>$available,'live_text'=>$liveText];
}

// Scan Products/Offers records (already decoded sheet rows) for new
// readings that disagree with a confirmed price, and record each as
// an open conflict. $db is a pipeline handle from molavi_domain_read
// (the same convention as molavi_domain_conflict_tick: record() and
// its log/event writes run on this handle). $settings is the
// autopilot settings array (conflict_tolerance, default 0.05).
// $provenance is 'live' on the host tick; 'test' in the harness.
// Never settles, never writes a price field. Never throws: one bad
// product is counted in errors and the scan continues.
// Returns ['scanned'=>int,'candidates'=>int,'created'=>int,
// 'existing'=>int,'no_conflict'=>int,'skipped'=>int,
// 'skipped_reasons'=>[reason=>count],'capped'=>bool,
// 'errors'=>[product_id=>code]].
function molavi_domain_conflict_detect_new(array $products,array $offers,SQLite3 $db,array $settings,float $now,string $provenance='live'): array {
    if(!in_array($provenance,['live','probe','test'],true))$provenance='probe';
    $summary=['scanned'=>0,'candidates'=>0,'created'=>0,'existing'=>0,'no_conflict'=>0,
        'skipped'=>0,'skipped_reasons'=>[],'capped'=>false,'errors'=>[]];
    $skip=function(string $reason)use(&$summary): void {
        $summary['skipped']++;
        $summary['skipped_reasons'][$reason]=($summary['skipped_reasons'][$reason]??0)+1;
    };
    molavi_domain_conflict_ensure_tables($db);
    $tolerance=(float)(($settings['conflict_tolerance']??0.05)?:0.05);
    $settingsVersion=function_exists('molavi_autopilot_settings_version')
        ?molavi_autopilot_settings_version($settings):'';
    $offersById=[];$offersByProduct=[];
    foreach($offers as $index=>$offer){
        if(!is_array($offer))continue;
        $oid=trim((string)molavi_domain_py_value($offer['Offer ID']??null,''));
        if($oid!==''&&!isset($offersById[$oid]))$offersById[$oid]=$offer;
        $pid=trim((string)molavi_domain_py_value($offer['Product ID']??null,''));
        if($pid!=='')$offersByProduct[$pid][]=['index'=>$index,'offer'=>$offer];
    }
    // Duplicate-product groups: distinct product_ids sharing one
    // normalised name + channel. The tick's existing check only counts
    // the same Product ID twice and misses same-name/different-id
    // products (e.g. سویا ۲۰۰گرمی هرول, گیلانی ۲۵۰گرم, چای شهرزاد
    // 400گرمی); a group with >1 id passes duplicate_product=true so
    // decide() returns open/ambiguous_product. Products with no
    // name are never grouped.
    $byId=[];$groupKey=[];$nameGroups=[];
    foreach($products as $record){
        if(!is_array($record))continue;
        $pid=trim((string)molavi_domain_py_value($record['Product ID']??null,''));
        if($pid===''||isset($byId[$pid]))continue;
        $byId[$pid]=$record;
        $name=(string)molavi_domain_py_value($record['Product Name']??null,'');
        $nameKey=$name!==''?(function_exists('molavi_domain_name_key')
            ?molavi_domain_name_key($name):molavi_domain_conflict_normalise_text($name)):'';
        if($nameKey==='')continue;
        $channel=trim((string)molavi_domain_py_value($record['Channel Username']??null,
            molavi_domain_py_value($record['Channel']??null,'')));
        $channel=function_exists('mb_strtolower')?mb_strtolower($channel,'UTF-8'):strtolower($channel);
        $key=$nameKey.'|'.$channel;
        $groupKey[$pid]=$key;
        $nameGroups[$key][$pid]=true;
    }
    foreach($byId as $productId=>$record){
        if($summary['created']>=MOLAVI_CONFLICT_DETECT_LIMIT){
            $summary['capped']=true;
            break;
        }
        $summary['scanned']++;
        try{
            // A fresh p_<hash> product has no confirmed price yet.
            if(str_starts_with($productId,'p_')){$skip('fresh_product');continue;}
            $productName=(string)molavi_domain_py_value($record['Product Name']??null,'');
            $latestOfferId=trim((string)molavi_domain_py_value($record['Latest Offer ID']??null,''));
            $detectedOffer=($latestOfferId!==''&&isset($offersById[$latestOfferId]))
                ?$offersById[$latestOfferId]:null;
            if($detectedOffer===null){$skip('no_detected_offer');continue;}
            $detectedPrice=molavi_domain_conflict_price($record['Sale Price']??null);
            if($detectedPrice<=0)$detectedPrice=molavi_domain_conflict_offer_price($detectedOffer);
            if($detectedPrice<=0){$skip('no_detected_price');continue;}
            $confirmedPrice=molavi_domain_conflict_price($record['Previous Sale Price']??null);
            if($confirmedPrice<=0){$skip('no_confirmed_price');continue;}
            // g3 rule gate: no evidence row, no confirmed price to
            // compare against — skip before any decision lookup.
            $evidence=molavi_domain_row($db,'SELECT * FROM supplier_price_evidence WHERE offer_id=?',[$productId]);
            if(!is_array($evidence)){$skip('no_evidence');continue;}
            // The matching prior offer: same product, not the latest,
            // price == Previous Sale Price. Prefer one with a 'confirm'
            // decision; otherwise the most recent by message time.
            $candidates=[];
            foreach($offersByProduct[$productId]??[] as $entry){
                $offer=$entry['offer'];
                $oid=trim((string)molavi_domain_py_value($offer['Offer ID']??null,''));
                if($oid===''||$oid===$latestOfferId)continue;
                if(molavi_domain_conflict_offer_price($offer)!==$confirmedPrice)continue;
                $candidates[]=['offer'=>$offer,'offer_id'=>$oid,
                    'time'=>molavi_domain_conflict_offer_time($offer),'index'=>$entry['index']];
            }
            if(!$candidates){$skip('no_prior_offer');continue;}
            $confirmedOffer=null;$confirmedDecision=null;
            foreach($candidates as $candidate){
                $decision=molavi_domain_conflict_latest_decision($db,
                    'ai:'.hash('sha256',$candidate['offer_id']),$candidate['offer_id']);
                if($decision!==null&&($decision['choice']??'')==='confirm'){
                    $confirmedOffer=$candidate;$confirmedDecision=$decision;break;
                }
            }
            if($confirmedOffer===null){
                usort($candidates,static fn(array $a,array $b): int =>
                    ($b['time']<=>$a['time'])?:($a['index']<=>$b['index']));
                $confirmedOffer=$candidates[0];
                $confirmedDecision=molavi_domain_conflict_latest_decision($db,
                    'ai:'.hash('sha256',$confirmedOffer['offer_id']),$confirmedOffer['offer_id']);
            }
            // A confirm decision that names a different price than the
            // Previous Sale Price contradicts the confirmed side —
            // fail closed rather than record against the wrong price.
            if($confirmedDecision!==null&&($confirmedDecision['choice']??'')==='confirm'){
                $fields=molavi_domain_decode((string)($confirmedDecision['fields_json']??''),[]);
                $decidedPrice=is_array($fields)
                    ?molavi_domain_conflict_price($fields['sale_price']??null):0;
                if($decidedPrice>0&&$decidedPrice!==$confirmedPrice){$skip('confirmed_mismatch');continue;}
            }
            $confirmedOfferRow=$confirmedOffer['offer'];
            $confirmedOfferId=$confirmedOffer['offer_id'];
            // Detected revision: the Products-based revision, the same
            // one the conflict tick compares the link check against.
            // Confirmed revision: the evidence revision when stored,
            // else the prior offer's own revision.
            $detectedRevision=function_exists('molavi_domain_source_revision')
                ?molavi_domain_source_revision($record):'';
            if($detectedRevision===''&&function_exists('molavi_domain_source_revision'))
                $detectedRevision=molavi_domain_source_revision($detectedOffer);
            $confirmedRevision=(string)($evidence['source_revision']??'');
            if($confirmedRevision===''&&function_exists('molavi_domain_source_revision'))
                $confirmedRevision=molavi_domain_source_revision($confirmedOfferRow);
            $regular=molavi_domain_conflict_price($record['Consumer Price']??null);
            if($regular<=0)$regular=molavi_domain_conflict_price($record['Actual Price']??null);
            $regular=$regular>0?$regular:null;
            $detected=molavi_domain_conflict_detect_reading($record,$detectedOffer,
                $detectedPrice,$detectedRevision,
                molavi_domain_conflict_available($detectedOffer['Stock Status']??($record['Stock Status']??null)),
                (string)molavi_domain_py_value($detectedOffer['Original Message']??null,''));
            $confirmed=molavi_domain_conflict_detect_reading($record,$confirmedOfferRow,
                $confirmedPrice,$confirmedRevision,true,'');
            $check=function_exists('molavi_domain_supplier_link_check_row')
                ?molavi_domain_supplier_link_check_row($db,$productId)
                :molavi_domain_row($db,'SELECT * FROM supplier_link_checks WHERE product_id=?',[$productId]);
            $group=$groupKey[$productId]??'';
            $context=['now'=>$now,'tolerance'=>$tolerance,'regular_price'=>$regular,
                'link_check'=>$check,
                'confirmed_evidence'=>['method'=>(string)($evidence['method']??''),
                    'verified_at'=>(string)($evidence['verified_at']??'')],
                'kept_match'=>null,'market_agreement'=>null,'market_quotes'=>[],
                'overridden'=>molavi_domain_conflict_has_override($db,$productId,
                    'price_detected_vs_confirmed',$detectedPrice),
                'duplicate_product'=>$group!==''&&count($nameGroups[$group]??[])>1,
                'source_deleted'=>is_array($check)&&($check['reason_code']??'')==='post_not_found',
                'current_revision'=>$detectedRevision,
                'case_id'=>'','settings_version'=>$settingsVersion];
            $decision=molavi_domain_conflict_decide($detected,$confirmed,$context);
            if(($decision['outcome']??'')==='no_conflict'){$summary['no_conflict']++;continue;}
            $summary['candidates']++;
            $kind=(string)($decision['kind']??'price_detected_vs_confirmed');
            $conflictId=molavi_domain_conflict_id($detected,$confirmed,$kind);
            // Idempotency guard: a row with this id already exists —
            // the existing tick re-decides it; record nothing again.
            if(molavi_domain_conflict_get($db,$conflictId)!==null){$summary['existing']++;continue;}
            // Never settle in this slice: an auto_settle decision is
            // recorded OPEN with skip 'awaiting_settle' so the conflict
            // tick (next step in the same autopilot tick) re-decides
            // and executes it under the master gate.
            if(($decision['outcome']??'')==='auto_settle'){
                $decision['outcome']='open';
                $decision['skip_reason']='awaiting_settle';
                $decision['note']=(string)($decision['note']??'')
                    .' Recorded open: a fresh check confirms the detected price; the conflict tick executes the settle (master-gated). This scan never settles.';
            }
            $context['case_id']='conflict:'.$conflictId;
            $recorded=molavi_domain_conflict_record($db,$decision,$detected,$confirmed,$context,$now,$provenance);
            if(!empty($recorded['recorded']))$summary['created']++;
            else $summary['errors'][$productId]='record_failed';
        }catch(Throwable $e){
            $summary['errors'][$productId]='detect_failed';
            error_log('[molavi-native] conflict_detect_failed product='.$productId);
        }
    }
    return $summary;
}

// Tick entry point: read Products/Offers from the autopilot tick's
// $tables and run the scan on one pipeline handle. Never throws — a
// failure returns an error summary and the autopilot tick continues
// to the conflict tick below.
function molavi_domain_conflict_detect_tick(array $tables,array $settings,float $now,string $provenance='live'): array {
    $products=function_exists('molavi_domain_records')
        ?molavi_domain_records($tables['Products']??[]):[];
    $offers=function_exists('molavi_domain_records')
        ?molavi_domain_records($tables['Offers']??[]):[];
    try{
        return molavi_domain_read('pipeline',static function(SQLite3 $db)use($products,$offers,$settings,$now,$provenance): array {
            return molavi_domain_conflict_detect_new($products,$offers,$db,$settings,$now,$provenance);
        });
    }catch(Throwable $e){
        error_log('[molavi-native] conflict_detect_failed');
        return ['scanned'=>0,'candidates'=>0,'created'=>0,'existing'=>0,'no_conflict'=>0,
            'skipped'=>0,'skipped_reasons'=>[],'capped'=>false,'errors'=>['detect'=>'detect_failed']];
    }
}

// ------------------------------------------------------------------ tick

// Reconstruct the two readings + context for one open conflict row,
// from the Products sheet record and the stored evidence. The
// detected reading's revision is the link check's source_revision
// when a check row exists (the revision the live post was re-read
// at), else the current product-record revision; the confirmed
// reading's revision is the verified evidence revision when one is
// stored. The tick never invents a revision: when the product record
// is gone, current_revision is '' and the decide call fails closed
// on product_not_in_sheet before any revision comparison runs.
function molavi_domain_conflict_tick_readings(array $row,?array $record,?array $checkRow,?array $evidence): array {
    $productId=(string)($row['product_id']??'');
    $basis=(string)($row['basis']??'');
    $pack=max(0,(int)($row['pack_count']??0));
    $currentRevision=$record!==null&&function_exists('molavi_domain_source_revision')
        ?(string)molavi_domain_source_revision($record):'';
    $detectedRevision=$checkRow!==null&&(string)($checkRow['source_revision']??'')!==''
        ?(string)$checkRow['source_revision']:$currentRevision;
    $detected=['product_id'=>$productId,'product_name'=>(string)($row['product_name']??''),
        'price'=>(int)($row['detected_price']??0),'basis'=>$basis,'pack_count'=>$pack,
        'offer_id'=>(string)($row['detected_offer_id']??''),'message_id'=>(string)($row['detected_message_id']??''),
        'revision'=>$detectedRevision,'available'=>true,'live_text'=>''];
    $confirmed=['product_id'=>$productId,'product_name'=>(string)($row['product_name']??''),
        'price'=>(int)($row['confirmed_price']??0),'basis'=>$basis,'pack_count'=>$pack,
        'offer_id'=>(string)($row['confirmed_offer_id']??''),'message_id'=>(string)($row['confirmed_message_id']??''),
        'revision'=>is_array($evidence)&&(string)($evidence['source_revision']??'')!==''
            ?(string)$evidence['source_revision']:'','available'=>true,'live_text'=>''];
    $regular=null;
    if($record!==null) {
        $raw=function_exists('molavi_domain_positive_price')
            ?(molavi_domain_positive_price($record['Consumer Price']??null)
                ?:molavi_domain_positive_price($record['Actual Price']??null))
            :((is_numeric($record['Consumer Price']??null)&&(float)$record['Consumer Price']>0)
                ?(float)$record['Consumer Price']:((is_numeric($record['Actual Price']??null)&&(float)$record['Actual Price']>0)
                    ?(float)$record['Actual Price']:null));
        if($raw!==null&&$raw>0)$regular=(int)$raw;
    }
    return ['detected'=>$detected,'confirmed'=>$confirmed,
        'current_revision'=>$currentRevision,'regular_price'=>$regular];
}

// Readings + context for the API owner-resolve path: the same
// reconstruction, plus the Woo product id (for the product_message_
// choices row) and the case id. The sheet read is best-effort: when
// the product record is gone the readings carry empty revisions and
// an accept_detected resolve fails 'readings_required' (fail closed);
// a keep_confirmed resolve needs no revision and still proceeds.
function molavi_domain_conflict_owner_readings(SQLite3 $db,array $row): array {
    $productId=(string)($row['product_id']??'');
    $record=null;
    if(function_exists('molavi_domain_sheets')&&function_exists('molavi_domain_records')) {
        try {
            foreach(molavi_domain_records(molavi_domain_sheets(['Products'],true)['Products']??[]) as $candidate) {
                if((string)($candidate['Product ID']??'')===$productId){$record=$candidate;break;}
            }
        } catch(Throwable $e) {$record=null;}
    }
    $check=function_exists('molavi_domain_supplier_link_check_row')
        ?molavi_domain_supplier_link_check_row($db,$productId)
        :molavi_domain_row($db,'SELECT * FROM supplier_link_checks WHERE product_id=?',[$productId]);
    $evidence=molavi_domain_row($db,'SELECT * FROM supplier_price_evidence WHERE offer_id=?',[$productId]);
    $readings=molavi_domain_conflict_tick_readings($row,$record,$check,is_array($evidence)?$evidence:null);
    $wooId=0;
    if(function_exists('molavi_domain_registered_products')) {
        try {
            foreach(molavi_domain_registered_products() as $registered) {
                if((string)($registered['source_record_id']??'')===$productId){$wooId=(int)($registered['woo_product_id']??0);break;}
            }
        } catch(Throwable $e) {$wooId=0;}
    }
    return ['detected'=>$readings['detected'],'confirmed'=>$readings['confirmed'],
        'regular_price'=>$readings['regular_price'],'woo_product_id'=>$wooId,
        'case_id'=>'conflict:'.(string)($row['conflict_id']??'')];
}

// Update an open conflict's note when the tick's re-decision carries a
// NEW skip reason, so the dashboard/digest always show the current
// reason. A note is only rewritten when the code actually changed —
// an unchanged skip is not re-logged and the note never grows one
// line per tick.
function molavi_domain_conflict_refresh_note(SQLite3 $db,array $row,array $decision,float $now): bool {
    $oldCode=molavi_domain_conflict_skip_code((string)($row['note']??''));
    $newCode=(string)($decision['skip_reason']??'');
    if(($decision['outcome']??'')==='ledger_only')$newCode=$newCode===''?'ledger_only':$newCode;
    if($newCode===$oldCode)return false;
    $note=trim((string)($row['note']??''));
    $note.=($note!==''?' ':'').(string)($decision['note']??'').' [skip: '.$newCode.']';
    molavi_domain_sql($db,'UPDATE message_conflicts SET note=? WHERE conflict_id=?',
        [$note,(string)$row['conflict_id']]);
    return true;
}

// One tick step over the open conflicts. For each open conflicted
// product: seed a link check when none exists (reuse
// molavi_domain_supplier_link_check_seed() — once per tick, not per
// product; a stale row is NOT re-seeded here, the link-check tick
// owns re-running due checks), then re-run decide, and call
// execute_settle ONLY when decide returns auto_settled (it
// re-validates at execution time). Master gate: a live/probe tick
// auto-settles only when the autopilot master is on; with the master
// off the conflict stays open with skip code 'master_off' and a
// tick_skip log row. Test provenance exercises the settle path
// regardless of master (harness only). Never execute on judge-only,
// never on stale data: a stale check, a revision mismatch, a third
// price, or a fresh override all fail closed and leave the conflict
// open. Every tick ACTION is logged to autopilot_log (gate
// 'conflict'): 'check_seeded' when a check row is created for the
// product, 'auto_settle' by execute_settle itself, 'tick_skip' /
// 'tick_ledger' when the re-decision carries a new skip reason. An
// unchanged fail-closed skip is NOT re-logged (the conflict row and
// its original log row already carry it) — otherwise the log would
// gain one row per open conflict per minute. Returns
// ['checked'=>int,'seeded'=>int,'settled'=>int,'skipped'=>int,
// 'errors'=>[product_id=>code]]. Never throws.
function molavi_domain_conflict_tick(?float $clock=null,string $provenance='live'): array {
    if(!in_array($provenance,['live','probe','test'],true))$provenance='probe';
    $now=$clock??microtime(true);
    $summary=['checked'=>0,'seeded'=>0,'settled'=>0,'skipped'=>0,'master_off'=>0,'errors'=>[]];
    try {
        $settings=function_exists('molavi_autopilot_settings')?molavi_autopilot_settings():[];
        $tolerance=(float)(($settings['conflict_tolerance']??0.05)?:0.05);
        // Master gate: a live/probe tick auto-settles only when the
        // autopilot master is on. Test provenance (the harness) exercises
        // the settle path regardless of master, the way the autopilot
        // rules treat live vs shadow; production live/probe runs respect
        // the master switch, so pausing the master pauses auto-settle.
        $canSettle=$provenance==='test'||!empty($settings['master_enabled']);
        $settingsVersion=function_exists('molavi_autopilot_settings_version')
            ?molavi_autopilot_settings_version($settings):'';
        $records=[];
        try {
            if(!function_exists('molavi_domain_sheets')||!function_exists('molavi_domain_records'))
                throw new RuntimeException('sheet_unavailable');
            $records=molavi_domain_records(molavi_domain_sheets(['Products'],true)['Products']??[]);
        } catch(Throwable $e) {
            $summary['errors']['sheet']='sheet_unavailable';
            return $summary;
        }
        $byId=[];$idCounts=[];
        foreach($records as $record) {
            $id=trim((string)($record['Product ID']??''));
            if($id==='')continue;
            $idCounts[$id]=($idCounts[$id]??0)+1;
            if(!isset($byId[$id]))$byId[$id]=$record;
        }
        return molavi_domain_read('pipeline',static function(SQLite3 $db)use($now,$provenance,$tolerance,
            $settingsVersion,$byId,$idCounts,$summary,$canSettle): array {
            molavi_domain_conflict_ensure_tables($db);
            molavi_domain_conflict_ensure_log($db);
            $open=molavi_domain_rows($db,"SELECT * FROM message_conflicts WHERE state='open'
                ORDER BY created_at ASC, conflict_id ASC LIMIT ?",[MOLAVI_CONFLICT_TICK_LIMIT]);
            $seedAttempted=false;
            foreach($open as $row) {
                $conflictId=(string)($row['conflict_id']??'');
                $productId=(string)($row['product_id']??'');
                $summary['checked']++;
                try {
                    $record=$byId[$productId]??null;
                    if($record===null) {
                        $decision=['outcome'=>'open','skip_reason'=>'product_not_in_sheet',
                            'note'=>'Product is no longer in the Products sheet; the conflict cannot be re-checked.'];
                        if(molavi_domain_conflict_refresh_note($db,$row,$decision,$now))
                            molavi_domain_autopilot_log($db,(string)($row['kind']??''),'conflict',$productId,
                                'conflict:'.$conflictId,['conflict_id'=>$conflictId,'code'=>'product_not_in_sheet'],
                                null,'tick_skip','fail_closed:product_not_in_sheet',$now,$provenance);
                        $summary['skipped']++;
                        continue;
                    }
                    $duplicate=($idCounts[$productId]??0)>1;
                    $check=function_exists('molavi_domain_supplier_link_check_row')
                        ?molavi_domain_supplier_link_check_row($db,$productId)
                        :molavi_domain_row($db,'SELECT * FROM supplier_link_checks WHERE product_id=?',[$productId]);
                    if($check===null&&!$seedAttempted) {
                        $seedAttempted=true;
                        if(function_exists('molavi_domain_supplier_link_check_seed')) {
                            try { molavi_domain_supplier_link_check_seed((int)$now); }
                            catch(Throwable $e) { $summary['errors'][$productId]='seed_failed'; }
                            $check=function_exists('molavi_domain_supplier_link_check_row')
                                ?molavi_domain_supplier_link_check_row($db,$productId)
                                :molavi_domain_row($db,'SELECT * FROM supplier_link_checks WHERE product_id=?',[$productId]);
                        }
                        if($check!==null) {
                            $summary['seeded']++;
                            molavi_domain_autopilot_log($db,(string)($row['kind']??''),'conflict',$productId,
                                'conflict:'.$conflictId,['conflict_id'=>$conflictId,
                                'link_check_ref'=>(string)($check['url']??$check['offer_id']??'')],
                                null,'check_seeded','seeded',$now,$provenance);
                        }
                    }
                    $evidence=molavi_domain_row($db,'SELECT * FROM supplier_price_evidence WHERE offer_id=?',[$productId]);
                    $readings=molavi_domain_conflict_tick_readings($row,$record,$check,is_array($evidence)?$evidence:null);
                    $context=['now'=>$now,'tolerance'=>$tolerance,'regular_price'=>$readings['regular_price'],
                        'link_check'=>$check,
                        'confirmed_evidence'=>is_array($evidence)
                            ?['method'=>(string)($evidence['method']??''),'verified_at'=>(string)($evidence['verified_at']??'')]:null,
                        'kept_match'=>null,'market_agreement'=>null,'market_quotes'=>[],
                        'overridden'=>molavi_domain_conflict_has_override($db,$productId,
                            (string)($row['kind']??'price_detected_vs_confirmed'),(int)($row['detected_price']??0)),
                        'duplicate_product'=>$duplicate,'source_deleted'=>false,
                        'current_revision'=>$readings['current_revision'],
                        'case_id'=>'conflict:'.$conflictId,'settings_version'=>$settingsVersion];
                    $decision=molavi_domain_conflict_decide($readings['detected'],$readings['confirmed'],$context);
                    if(($decision['outcome']??'')==='auto_settle') {
                        if(!$canSettle) {
                            // Master gate: the autopilot master is off, so a
                            // live/probe tick must not auto-settle. Fail
                            // closed — the conflict stays open, and the skip
                            // is logged once (refresh_note returns false
                            // while the code is unchanged, so a paused master
                            // does not spam the log one row per tick).
                            $summary['skipped']++;
                            $summary['master_off']++;
                            $gateDecision=['outcome'=>'open','skip_reason'=>'master_off',
                                'note'=>'Autopilot master is off; auto-settle is paused — conflict stays open for the owner.'];
                            if(molavi_domain_conflict_refresh_note($db,$row,$gateDecision,$now))
                                molavi_domain_autopilot_log($db,(string)($row['kind']??''),'conflict',$productId,
                                    'conflict:'.$conflictId,['conflict_id'=>$conflictId,'code'=>'master_off'],
                                    null,'tick_skip','fail_closed:master_off',$now,$provenance);
                            continue;
                        }
                        $executed=molavi_domain_conflict_execute_settle($db,$conflictId,
                            $readings['detected'],$readings['confirmed'],$context,$now,$provenance);
                        if(!empty($executed['executed'])) {
                            $summary['settled']++;
                        } else {
                            $summary['skipped']++;
                            $code=(string)($executed['code']??'open');
                            $fresh=molavi_domain_conflict_get($db,$conflictId);
                            if($fresh!==null&&molavi_domain_conflict_skip_code((string)($fresh['note']??''))!==$code)
                                molavi_domain_autopilot_log($db,(string)($row['kind']??''),'conflict',$productId,
                                    'conflict:'.$conflictId,['conflict_id'=>$conflictId,'code'=>$code],
                                    null,'tick_skip','fail_closed:'.$code,$now,$provenance);
                        }
                        continue;
                    }
                    $summary['skipped']++;
                    if(($decision['outcome']??'')==='ledger_only') {
                        if(molavi_domain_conflict_refresh_note($db,$row,$decision,$now))
                            molavi_domain_autopilot_log($db,(string)($row['kind']??''),'conflict',$productId,
                                'conflict:'.$conflictId,['conflict_id'=>$conflictId,
                                'code'=>(string)($decision['skip_reason']??'ledger_only')],
                                null,'tick_ledger','ledger_only:'.(string)($decision['skip_reason']??''),$now,$provenance);
                    } elseif(molavi_domain_conflict_refresh_note($db,$row,$decision,$now)) {
                        molavi_domain_autopilot_log($db,(string)($row['kind']??''),'conflict',$productId,
                            'conflict:'.$conflictId,['conflict_id'=>$conflictId,
                            'code'=>(string)($decision['skip_reason']??'open')],
                            null,'tick_skip','fail_closed:'.(string)($decision['skip_reason']??'open'),$now,$provenance);
                    }
                } catch(Throwable $e) {
                    $summary['errors'][$productId]='tick_failed';
                    error_log('[molavi-native] conflict_tick_failed product='.$productId);
                }
            }
            return $summary;
        });
    } catch(Throwable $e) {
        $summary['errors']['tick']='tick_failed';
        error_log('[molavi-native] conflict_tick_failed');
        return $summary;
    }
}

