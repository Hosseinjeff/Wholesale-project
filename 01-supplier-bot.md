# 01 Supplier bot and extraction

Source revision `dd7367d`.

Use this chunk for Telegram admission, message identity, model results, attachments and processing failures. WordPress owns the durable business state. The Railway Python process handles bot input and executes extraction work. Catalog review and publication are covered in chunks 02 and 03.

## From Telegram to a recorded result

1. Telegram POSTs to `/webhook` with its configured webhook secret. `handle_inbound_update` routes callbacks, literal replies to pending price prompts, and new source messages. Private sender admission follows an operator allowlist and WordPress-owned enrollment receipts. Group chat posts are ignored. Keep typed price replies and the dedicated Bale text path compatible when touching Telegram buttons.
2. Source identity distinguishes a channel update, a channel forward, and an owner submission. Save message and channel identifiers and the original supplier timestamp when present. A later owner forward, replay or confirmation does not make an old supplier price current. Raw message revisions and derived product or offer records have different identities.
3. Durable intake writes the message before success. A batch job walks saved intake, keeps source-level outcomes, and hands eligible data to guarded downstream work. Use `catalog/durable.py` for receipt keys, leases, job retry and reconciliation; use `run_durable_handoff` in `app.py` to trace the queue dispatch. Preserve the ability to replay a saved message without duplicating accepted offers or erasing a newer owner decision.
4. Extract products from message text and captions. A photo may be attached and inspected separately. Photo-only input closes as `attachment_only` with no model task. The old OCR action is retired. An extraction with no candidates, a provider failure, and an accepted offer are separate outcomes. Preserve title, variant, unit, package count, price role and source evidence when reviewing or replaying a run.
5. Inline price buttons are tied to the current private chat and prompt. A correction opens a numeric reply in toman. Stale prompts, duplicate callbacks and expired numeric replies must leave the newer prompt untouched. Publication after a decision uses the existing durable workflow.

## Model and evidence boundaries

- `catalog/gemini.py` defines the structured extraction prompt, validation and extraction policy fingerprint. Replay that changes the prompt, parser or configured model must retain its policy version. Keep variant-local facts with the variant. Keep extraction output and owner-accepted facts distinct.
- `catalog/google_quota.py` owns free-model budgeting, cooldown and deferral. Quota waits retain a due time and do not spend a normal failure attempt. Model eligibility and available quota need provider checks. A reference suggestion uses its own task and quota, and requires explicit owner action.
- Media metadata is stored with the source. Relay authorized Telegram photos only when needed for source or storefront evidence. Never include a bot token in the returned URL or the browser payload.

## Recovery and reconciliation

Keep `no_product_candidate` recoverable for owner review or re-extraction. Reserve `owner_rejected` for an actual owner decision. A failed batch can close through recovery after every expected source is accounted for and the applicable catalog sync is verified. Inspect the inbox, saved source outcomes, failed job receipts and publication result before choosing replay.

## Full source

- [Webhook, intake and durable dispatch](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/app.py)
- [Intake receipts, job records, lease ownership and retry](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/durable.py)
- [AI extraction policy and structured output](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/gemini.py)
- [Model budgets, quotas and cooldown](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/google_quota.py)
- [Prompt-bound callback and numeric reply handling](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/bot_ui.py)
- [Message image and album metadata](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/media.py)
- [Operator controls and replay guarantees](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/bot-button-workflow.md)
- [Text-only extraction and model routing](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/free-google-reference-routing.md#text-only-intake--owner-instruction-2026-11-17)
- [Webhook and normalized source cases](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_inbound.py)
- [Signed callback and stale prompt cases](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_bot_ui.py)
- [Text extraction and structured output cases](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_gemini.py)
- [Quota and routing cases](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_google_free_routing.py)
- [Extraction outcome classification and saved-message replay](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/sync.py)
- [Native source, job and WooCommerce receipt reconciliation](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-reconciliation.php)
- [Failed-batch closure and replay evidence](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/pipeline-readiness.md#failed-batch-recovery--2026-11-05)

## Selected source

The webhook and source normalization show where authentication, origin handling and the supplier timestamp enter the pipeline.

### Webhook authentication

```python
@app.route('/webhook', methods=['POST'])
def telegram_webhook():
    """Handle Telegram webhook."""
    expected = (os.getenv('TELEGRAM_WEBHOOK_SECRET') or '').strip()
    sent = request.headers.get('X-Telegram-Bot-Api-Secret-Token') or ''
    if not expected or not hmac.compare_digest(sent, expected):
        return jsonify({'status': 'unauthorized'}), 401
    try:
        update_json = request.get_json()
        if not update_json:
            return jsonify({'status': 'error', 'message': 'No JSON data'}), 400
        return handle_inbound_update(update_json, 'telegram')
    except Exception as e:
        logger.error(f"Webhook error: {str(e)}")
        return jsonify({'status': 'error', 'message': str(e)}), 500
```

[app.py, lines 1110–1124](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/app.py#L1110-L1124)

### Origin and timestamp basis

```python
def inbound_payload(message, channel):
    """Build the sheet payload for one Telegram or Bale update."""
    chat = message.get('chat') if isinstance(message.get('chat'), dict) else {}
    legacy_origin = message.get('forward_from_chat')
    if channel == 'telegram' and 'forward_origin' not in message and isinstance(legacy_origin, dict) and legacy_origin.get('type') == 'channel':
        message = {**message, 'forward_origin': {'type': 'channel', 'chat': legacy_origin,
                   'message_id': message.get('forward_from_message_id'), 'date': message.get('forward_date')}}
    if channel == 'telegram' and str(chat.get('type') or '') == 'channel':
        data = extract_direct_data(message, channel)
        source = 'channel'
    elif channel == 'telegram' and 'forward_origin' in message:
        data = extract_forward_data(message)
        source = 'forward'
    elif channel == 'bale' and ('forward_from_chat' in message or 'forward_from' in message):
        data = extract_bale_forward_data(message)
        source = 'forward'
    elif message.get('text') or message.get('caption') or get_media_type(message):
        data = extract_direct_data(message, channel)
        source = 'direct'
    else:
        return None, 'ignored'

    # A private message proves when the owner sent it, not when the supplier
    # updated its offer. Preserve that distinction so owner-submitted text cannot
    # silently reset supplier-price freshness.
    if source == 'channel':
        data['source_timestamp_basis'] = 'supplier_channel_update'
    elif source == 'forward' and channel == 'telegram':
        origin = message.get('forward_origin') if isinstance(message.get('forward_origin'), dict) else {}
        data['source_timestamp_basis'] = (
            'supplier_channel_forward' if origin.get('type') == 'channel' else 'owner_forward'
        )
    elif source == 'forward':
        data['source_timestamp_basis'] = 'forward_receipt'
    elif private_chat(data):
        data['source_timestamp_basis'] = 'owner_submission'
    else:
        data['source_timestamp_basis'] = 'unverified_direct'

    if not data.get('chat_id'):
        data['chat_id'] = (message.get('chat') or {}).get('id')
    stamp_inbound(data, message)
    return data, source
```

[app.py, lines 939–981](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/app.py#L939-L981)

### Versioned extraction policy

```python
def extraction_policy_version():
    """Fingerprint the text-only extraction prompt, model, and parser policy revision."""
    try:
        model = gemini_model()
    except GeminiError:
        model = 'invalid-model-configuration'
    values = {
        'revision': _EXTRACTION_POLICY_REVISION,
        'model': model,
        'message_prompt': _MESSAGE_PROMPT,
        'message_schema': _MESSAGE_SCHEMA,
    }
    if os.getenv('GOOGLE_FREE_ROUTING', '').strip() == '1':
        values['free_routing_models'] = os.getenv('GOOGLE_FREE_MODELS', '')
    material = json.dumps(values, ensure_ascii=False, sort_keys=True, separators=(',', ':'))
    return 'gemini-' + hashlib.sha256(material.encode()).hexdigest()[:16]
```

[catalog/gemini.py, lines 116–131](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/gemini.py#L116-L131)
