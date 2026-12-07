# 06 Runtime, state and release

Source revision `dd7367d`.

Use this chunk for the WordPress cutover, queue ownership, Railway sleep and releases. GitHub `main` is the release source for Staging and production. Keep source revisions, deployed revisions and actual runtime health separate.

## State and scheduling

- WordPress holds canonical business state and durable job data in its protected state host. It owns the local schedules, webhook-facing workflows that have been ported, and the native WooCommerce publication and order workflows. WordPress jobs and Railway jobs share persisted executor ownership and lease semantics. Preserve one writer per operation. Old Railway volumes and inactive WordPress state candidates are retained for recovery and require verified transfer receipts before use.
- Railway is an on-demand Python bot executor. Keep one Gunicorn worker, durable admission before acknowledging Telegram input, and short-lived background work. A worker drains its runnable leases, reports the next due time to WordPress, and stops. Health and read endpoints must be inert with respect to worker start, polling and memory reclamation. Use `catalog/memory.py:start_background` for worker threads that participate in idle heap accounting.
- The WordPress minute cron checks due work and runs native tasks that belong on WordPress. Only due external executor work requests a Railway wake. The allowed maintenance kinds are Sheets sync, reference refresh, outbox and housekeeping. Keep connector calls bounded. Distinguish sleeping, intentionally removed, failed and running deployments using Railway's control plane.
- Google Sheets supports selected operational projections, reconciliation and preserved compatibility. Use versioned receipts for imports or projections and explicit conflict decisions before accepting competing edits. An older Apps Script snapshot exists for recovery and historical parity. The current branch architecture follows the native WordPress cutover; verify the active script, triggers and external refetch server independently when working on legacy recovery.

## Sheets conflict and transfer rules

- Keep normalized Product fields editable in Sheets and retain append-only source evidence and stable IDs. Apply one-sided changes through the native reconciliation path. Preserve both values for simultaneous differences until the owner decides. A deliberate Sheet override can publish to WooCommerce while keeping the original supplier evidence intact.
- Back up both native WooCommerce data and the private WordPress-hosted SQLite ledgers. Preserve schema versions, source IDs, pending jobs and decision and commit receipts during transfer. The state host validates transaction previews again at commit and rejects a stale read. Retries use the same transaction identity.

## Change and verification

1. Start in Staging. Make changes on the full git checkout, review the affected PHP or Python path and run focused tests with synthetic fixtures. Keep business data outside git.
2. Use the committed and pushed source for releases. WordPress files go through `tools/deploy_wordpress_plugin.py`. It reads deployed files before updating, preserves a rollback copy, and checks the deployed file contents. Keep private runtime configuration out of the upload. Verify the staging plugin and runtime components before a live promotion.
3. Pin Railway to the reviewed backend revision for each environment. A frontend or documentation-only change does not need a Railway redeploy. Keep the text-only intake and existing model routing applied when changing backend pins.
4. Verify the hosted revision and scoped workflow receipts. Confirm actual WordPress cron and native state custody before changing the worker mode. Check queue age, lease ownership, due times, and event receipts alongside HTTP and deployment status. A Railway application missing its deployment and a healthy instance sleeping under the idle policy call for different diagnosis.

## Full source

- [Project release and continuity requirements](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/AGENTS.md)
- [WordPress custody and deployment cutover evidence](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/native-wordpress-workflows.md#final-live-cutover)
- [On-demand execution and memory baseline](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/railway-on-demand-runtime.md)
- [Deployment procedure for both WordPress components](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/site-change-workflow.md#deploying-plugin-code)
- [WordPress scheduler and wake state](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-runtime-host.php)
- [Canonical state host and transaction boundary](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-state-host.php)
- [Workflow gateway and forwarding contracts](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/wordpress_workflows.py)
- [Runtime mode, due work and maintenance scheduling](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/runtime_host.py)
- [Queue ownership, idempotency and lease lifecycle](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/durable.py)
- [Background work and idle memory guards](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/memory.py)
- [Verified WordPress deployment CLI](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tools/deploy_wordpress_plugin.py)
- [State host transaction and receipt tests](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/state_host_transactions.php)
- [WordPress scheduler behavior](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/runtime_host_scheduler.php)
- [Railway on-demand and due-work tests](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_runtime_host.py)
- [Quiescence and worker memory tests](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/test_memory_reclamation.py)
- [Normalized product reconciliation and owner override](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/shop-wp/molavi-shop/runtime-host/molavi-domain-sheet-conflicts.php)
- [State custody transfer and reversible verification](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/docs/wordpress-state-executor.md#transfer-and-verification)
- [Native Sheet conflict and precedence cases](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/tests/native_sheet_conflicts.php)

## Selected source

The deploy manifest enables sleeping. Runtime due-work calculation excludes jobs owned by WordPress. A lease is required to finish a claimed job and record its result.

### Railway deployment manifest

```json
{
  "build": {
    "builder": "DOCKERFILE"
  },
  "deploy": {
    "healthcheckPath": "/health",
    "sleepApplication": true,
    "healthcheckTimeout": 5,
    "restartPolicyType": "ON_FAILURE"
  }
}
```

[railway.json, lines 1–11](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/railway.json#L1-L11)

### Next due Railway work

```python
def next_work_at(queue, *, now=None):
    now=time.time() if now is None else now
    with queue.connect() as db:
        if db.execute('SELECT 1 FROM inbox WHERE batch_id IS NULL LIMIT 1').fetchone():return now
        row=db.execute("""SELECT MIN(CASE WHEN state='queued' THEN available ELSE expires END) AS due FROM jobs
            WHERE state IN ('queued','running') AND kind NOT IN
            (SELECT kind FROM molavi_state_executors WHERE host='wordpress')""").fetchone()
    return float(row['due']) if row and row['due'] is not None else None
```

[catalog/runtime_host.py, lines 80–87](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/runtime_host.py#L80-L87)

### Claim an eligible job

```python
    def claim(self, job_id=None):
        now=time.time(); lease=uuid.uuid4().hex
        with self.connect() as db:
            db.execute('BEGIN IMMEDIATE')
            row=db.execute('''SELECT * FROM jobs WHERE (state='queued' AND available<=?
                OR state='running' AND expires<?)
                AND kind NOT IN (SELECT kind FROM molavi_state_executors WHERE host='wordpress')
                AND (? IS NULL OR id=?) ORDER BY rowid LIMIT 1''',
                (now,now,job_id,job_id)).fetchone()
            if not row:return None
            db.execute("UPDATE jobs SET state='running',lease=?,expires=?,attempts=attempts+1 WHERE id=?",
                       (lease,now+900,row['id']))
        return {**dict(row),'payload':json.loads(row['payload']),'lease':lease,'attempts':row['attempts']+1}
```

[catalog/durable.py, lines 1005–1017](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/durable.py#L1005-L1017)

### Record the result only under the current lease

```python
    def finish(self, job, result, *, state='done', error=None, retry_at=None, count_attempt=True):
        available = (time.time()+min(300,2**min(job['attempts'],8))
                     if retry_at is None else float(retry_at))
        with self.connect() as db:
            updated=db.execute('''UPDATE jobs SET state=?,result=?,error=?,available=?,lease=NULL,expires=NULL,
                attempts=MAX(0,attempts-?)
                WHERE id=? AND state='running' AND lease=?''',
                (state,self.encode(result),error,available,int(not count_attempt),
                 job['id'],job['lease']))
            if updated.rowcount!=1: raise JobConflict('Worker lease no longer owns this receipt')
```

[catalog/durable.py, lines 1019–1028](https://github.com/Hosseinjeff/Wholesale-project/blob/dd7367d8e9026e743dce2efef4f2d9d984e9a681/catalog/durable.py#L1019-L1028)
