"""Conservative reference candidates and price-role hints for item review.

No supplier value is overwritten. Callers must first enforce reference freshness and
preserve the snapshot/confirmation workflow; this module does not activate data.
"""
from difflib import SequenceMatcher
from math import isfinite
import hashlib
import json
import re
from catalog.measurements import measurement_signature, normalize_measurement_tokens
from catalog.product_identity import canonical_name_key
from .importer import normalize_name, HEADERS

try:
    from rapidfuzz.fuzz import ratio as _rapid_ratio
except ImportError:  # Keep the matcher usable in minimal desktop/test installs.
    _rapid_ratio = None


def _similarity(left, right):
    """Return the existing normalized sequence ratio using the fast native scorer."""
    if _rapid_ratio is not None:
        return _rapid_ratio(left, right) / 100.0
    return SequenceMatcher(None, left, right).ratio()


def _text(value):
    return normalize_name(str(value or ''))


def _name(value):
    """Normalize explicit size tokens before punctuation is removed for matching."""
    return _text(normalize_measurement_tokens(str(value or '')))


def _number(value):
    if isinstance(value,bool):return 0
    try:
        result=float(value or 0)
        return result if isfinite(result) and result > 0 else 0
    except (TypeError,ValueError):return 0


def package_count(product):
    value = _number(product.get('package_count'))
    if value:
        return value
    packaging = str(product.get('packaging') or product.get('name') or '')
    match = re.search(r'(?<!\d)(\d{1,4})\s*(?:عددی|تایی|عدد|ف|تکه|قوطی|بسته)', packaging)
    return float(match.group(1)) if match else 0


def product_signature(product):
    """Stable identity for a human-approved mapping, scoped to its snapshot."""
    identity = [
        _name(product.get('clean_name') or product.get('name')),
        _text(product.get('brand')),
        _text(product.get('category')),
        _text(product.get('variant') or product.get('variation_type')),
        str(package_count(product) or ''),
        _text(product.get('volume')),
        _text(product.get('weight')),
    ]
    return hashlib.sha256(json.dumps(identity, ensure_ascii=False, separators=(',', ':')).encode()).hexdigest()


def _reference(row):
    return {'reference_id': str(row[16] or row[2]), 'name': str(row[0]),
            'clean_name': str(row[1] or row[0]),
            'unit_price': _number(row[4]), 'package_price': _number(row[3]),
            'consumer_price': _number(row[5]), 'package_count': _number(row[6]),
            'unit_label': str(row[7] or ''), 'volume': str(row[8] or ''),
            'weight': str(row[9] or ''), 'variant': str(row[11] or ''),
            'brand': str(row[12] or ''), 'category': str(row[13] or '')}


def _attribute_comparisons(incoming, candidate, components, source_values):
    labels = {'name': 'نام', 'brand': 'برند', 'category': 'دسته',
              'variant': 'طعم/مدل', 'package_count': 'تعداد در بسته',
              'volume': 'حجم', 'weight': 'وزن'}
    result = []
    for key, label in labels.items():
        source = str(source_values.get(key) or '').strip()
        normalized_source = str(incoming.get(key) or '').strip()
        reference = str(candidate.get(key) or '').strip()
        if not normalized_source:
            state = 'not_provided'
        elif not reference:
            state = 'reference_missing'
        elif key == 'name':
            similarity = float(components.get(key) or 0)
            state = 'match' if similarity >= .92 else ('close' if similarity >= .72 else 'conflict')
        elif key == 'package_count':
            state = 'match' if _number(normalized_source) == _number(reference) else 'conflict'
        elif key in {'volume', 'weight'}:
            state = 'match' if normalized_source == _name(reference) else 'conflict'
        else:
            state = 'match' if normalized_source == _text(reference) else 'conflict'
        result.append({'key': key, 'label': label, 'source': source,
                       'reference': reference, 'state': state})
    return result


class RankedCandidateIndex:
    """Prepare a reference snapshot once, then cheaply rank many incoming products."""

    weights = {'name': .45, 'brand': .14, 'category': .12, 'variant': .10,
               'package_count': .07, 'volume': .06, 'weight': .06}

    def __init__(self, rows):
        self.rows = []
        for row in rows:
            if not isinstance(row, (list, tuple)) or len(row) != len(HEADERS):
                continue
            candidate = _reference(row)
            if not candidate['reference_id']:
                continue
            title = _text(re.sub(r'[（(][^）)]*[）)]', ' ', candidate['name']))
            self.rows.append((candidate, {
                'name': _name(row[1] or row[0]),
                'brand': _text(row[12]),
                'category': _text(row[13]),
                'variant': _text(row[11]),
                'package_count': str(_number(row[6]) or ''),
                'volume': _name(row[8]),
                'weight': _name(row[9]),
            }, f' {title} '))

    def ranked_candidates(self, product, *, limit=10):
        """Rank suggestions for the owner. A score never approves a match by itself."""
        weights = self.weights
        incoming = {
            'name': _name(product.get('clean_name') or product.get('name')),
            'brand': _text(product.get('brand')),
            'category': _text(product.get('category')),
            'variant': _text(product.get('variant') or product.get('variation_type')),
            'package_count': str(package_count(product) or ''),
            'volume': _name(product.get('volume')),
            'weight': _name(product.get('weight')),
        }
        source_values = {
            'name': str(product.get('clean_name') or product.get('name') or '').strip(),
            'brand': str(product.get('brand') or '').strip(),
            'category': str(product.get('category') or '').strip(),
            'variant': str(product.get('variant') or product.get('variation_type') or '').strip(),
            'package_count': str(package_count(product) or ''),
            'volume': str(product.get('volume') or '').strip(),
            'weight': str(product.get('weight') or '').strip(),
        }
        if not incoming['name']:
            return []
        if re.fullmatch(r'(?:در )?\d+ (?:طعم|مزه|رنگ|مدل|نوع)(?: (?:موجود|مختلف|متنوع))?', incoming['variant']):
            incoming['variant'] = ''
        scored = []
        identity_matches = []
        brand = incoming['brand']
        brand_in_supplier_title = brand and f' {brand} ' in f" {incoming['name']} "
        for reference, right_values, catalog_title in self.rows:
            if brand_in_supplier_title and not right_values['brand']:
                for modifier in ('طرح', 'سبک', 'شبیه'):
                    catalog_title = catalog_title.replace(f' {modifier} {brand} ', ' ')
                if f' {brand} ' in catalog_title:
                    right_values = {**right_values, 'brand': brand}
                    reference = {**reference, 'brand': source_values['brand']}
            same_brand = bool(brand and brand == right_values['brand'])
            variant = incoming['variant']
            if same_brand and variant and not right_values['variant'] and f' {variant} ' in f" {right_values['name']} ":
                right_values = {**right_values, 'variant': variant}
                reference = {**reference, 'variant': source_values['variant']}
            components = {}
            weighted, denominator = 0.0, 0.0
            for key, weight in weights.items():
                left = incoming[key]
                if not left:
                    continue
                right = right_values[key]
                denominator += weight
                score = _similarity(left, right) if right else 0.0
                components[key] = round(score, 4)
                weighted += weight * score
            score = weighted / denominator if denominator else 0.0
            if not same_brand and (score < .35 or components.get('name', 0) < .35):
                continue
            candidate = {**reference}
            candidate.update({
                'score': round(score, 4), 'component_scores': components,
                'name_similarity': round(components.get('name', 0), 4),
                'comparisons': _attribute_comparisons(incoming, candidate, components, source_values),
            })
            supplier_price = _number(
                product.get('supplier_price') or product.get('detected_price')
                or product.get('sale_price') or product.get('price'))
            if supplier_price:
                candidate['supplier_price'] = supplier_price
                candidate['price_role_hint'] = price_role_hint(supplier_price, candidate)
            (identity_matches if same_brand else scored).append(candidate)
        ranked = identity_matches or scored
        count = (_number(incoming['package_count']) if identity_matches and brand_in_supplier_title and not any(
            incoming[key] for key in ('variant', 'volume', 'weight')) else 0)
        ranked.sort(key=lambda item: (
            not (count and item['package_count'] == count),
            -item['score'], item['reference_id']))
        return ranked[:max(1, min(int(limit), 20))]


def ranked_candidates(product, rows, *, limit=10):
    """Rank suggestions for one product, preserving the shared index API."""
    return RankedCandidateIndex(rows).ranked_candidates(product, limit=limit)


def explicit_reference_conflicts(product, reference):
    """Compare stated identity facts in code; missing facts never establish conflict.

    Brand/variant spelling disagreements require review, rather than an automatic
    alias assumption. Measurements compare exact base units, including the older
    parser's use of the volume column for weights.
    """
    conflicts = []
    for key in ('brand', 'variant'):
        left = product.get(key) or (product.get('variation_type') if key == 'variant' else '')
        right = reference.get(key)
        if left and right and _text(left) != _text(right):
            conflicts.append(key)
    left_count = _number(product.get('package_count'))
    right_count = _number(reference.get('package_count'))
    if left_count and right_count and left_count != right_count:
        conflicts.append('package_count')
    left_text = ' '.join(str(product.get(key) or '') for key in ('volume', 'weight'))
    right_text = ' '.join(str(reference.get(key) or '') for key in ('volume', 'weight'))
    for kind in ('volume', 'weight'):
        left = set(measurement_signature(left_text, kind))
        right = set(measurement_signature(right_text, kind))
        if left and right and left != right:
            conflicts.append(kind)
    return conflicts


def ambiguous_reference_names(rows):
    """Canonical reference names claimed by more than one distinct reference ID.

    Returns ``{canonical_name_key: [reference_id, ...]}`` for the duplicated
    names only. A duplicated name means the catalog itself disagrees about
    which row is the product, so no automatic pick may rely on that name.
    """
    by_name = {}
    for row in rows or []:
        if not isinstance(row, (list, tuple)) or len(row) != len(HEADERS):
            continue
        reference = _reference(row)
        key = canonical_name_key(reference.get("clean_name") or reference.get("name"))
        reference_id = reference.get("reference_id") or ""
        if not key or not reference_id:
            continue
        by_name.setdefault(key, set()).add(reference_id)
    return {key: sorted(ids) for key, ids in by_name.items() if len(ids) > 1}


def candidate_match(product, rows, *, overrides=None):
    """Exact normalized identity plus strict explicit-attribute agreement.

    Unspecified attributes cannot confirm an explicitly specified one. Multiple
    candidates and conflicting attributes require operator review, not selection.
    """
    name=_name(product.get('clean_name') or product.get('name'))
    if not name:return {'state':'needs_review','reason':'missing_name','candidates':[]}
    candidates=[]
    for row in rows:
        if not isinstance(row,(list,tuple)) or len(row)!=len(HEADERS):
            return {'state':'needs_review','reason':'invalid_reference_rows','candidates':[]}
        if _name(row[1] or row[0]) != name:continue
        compatible=True
        for key,index in (('brand',12),('variant',11),('volume',8),('weight',9)):
            incoming=_text(product.get(key) or (product.get('variation_type') if key == 'variant' else ''))
            reference=_text(row[index])
            if key in {'volume','weight'}:
                # The message parser historically places explicit gram/kilo
                # markers in its `volume` field; compare either measurement
                # against both source columns while keeping labels separate.
                source_value = str(product.get(key) or '')
                reference_value = ' '.join(str(row[i] or '') for i in (8, 9))
                kinds = [kind for kind in ('volume', 'weight')
                         if measurement_signature(source_value, kind)]
                if kinds:
                    if any(set(measurement_signature(source_value, kind)) !=
                           set(measurement_signature(reference_value, kind)) for kind in kinds):
                        compatible=False;break
                else:
                    alternatives={reference,_text(row[8]),_text(row[9])}-{''}
                    if incoming and incoming not in alternatives:compatible=False;break
            elif incoming and (not reference or incoming != reference):compatible=False;break
        incoming_count=_number(product.get('package_count'))
        reference_count=_number(row[6])
        if incoming_count and (not reference_count or incoming_count!=reference_count):compatible=False
        if compatible:
            candidates.append(_reference(row))
    pinned = (overrides or {}).get(product_signature(product))
    if isinstance(pinned, dict):
        selected = next((candidate for candidate in (_reference(row) for row in rows
            if isinstance(row, (list, tuple)) and len(row) == len(HEADERS))
            if candidate['reference_id'] == str(pinned.get('reference_id') or '')), None)
        if selected:
            selected['owner_price_role'] = str(pinned.get('price_role') or '')
            selected['owner_decision_id'] = str(pinned.get('decision_id') or '')
            return {'state':'candidate','reason':'owner_approved_mapping','candidates':[selected]}
    if not candidates:return {'state':'needs_review','reason':'no_compatible_reference','candidates':[]}
    if len(candidates)==1:
        # An attribute may single out one row, but when the catalog lists the
        # same normalised name under several reference IDs the name itself is
        # duplicated: fail closed for an owner dedupe/pick instead of
        # auto-selecting one of the duplicates.
        if canonical_name_key(product.get('clean_name') or product.get('name')) in ambiguous_reference_names(rows):
            return {'state':'needs_review','reason':'ambiguous_reference_name','candidates':[]}
    if len(candidates)>1:return {'state':'needs_review','reason':'multiple_candidates','candidates':candidates}
    if not candidates[0]['reference_id']:
        return {'state':'needs_review','reason':'missing_reference_identity','candidates':candidates}
    return {'state':'candidate','reason':'exact_compatible_identity','candidates':candidates}


def price_role_hint(advertised_price, reference):
    """Offer an auditable unit/carton hint using recovered 35%/.15 heuristics.

    The original supplier amount remains unchanged. This is not an instruction to
    apply the role automatically or a confidence-calibrated probability.
    """
    price=_number(advertised_price)
    unit=_number(reference.get('unit_price'))
    package=_number(reference.get('package_price'))
    if not price or not unit or not package or unit==package:
        return {'role':'needs_review','reason':'insufficient_reference'}
    unit_distance=abs(price-unit)/unit
    package_distance=abs(price-package)/package
    if min(unit_distance,package_distance)>0.35 or abs(unit_distance-package_distance)<0.15:
        return {'role':'needs_review','reason':'ambiguous_or_distant'}
    return {'role':'unit' if unit_distance < package_distance else 'package',
            'reason':'reference_scale_hint','supplier_price':price,
            'unit_distance':unit_distance,'package_distance':package_distance}
