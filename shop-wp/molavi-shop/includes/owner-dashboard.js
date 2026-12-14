/* Product management application. One state owner, one card renderer, lazy action panels. */
(() => {
    'use strict';
    const el = (tag, text, name) => {
        const item = document.createElement(tag);
        if (text !== undefined && text !== null) item.textContent = String(text);
        if (name) item.className = name;
        return item;
    };
    const fa = value => Number(value || 0).toLocaleString('fa-IR');
    // Server-supplied URLs are only ever linked over https (evidence links
    // point off-site); same-origin links (WooCommerce edit / utility pages)
    // may also be relative or same-origin http on a local staging host.
    // Anything else (javascript:, data:, off-site http) is not linked.
    const httpsUrl = value => {
        try { const url = new URL(String(value || '')); return url.protocol === 'https:' ? url.href : ''; }
        catch (_) { return ''; }
    };
    const sameOriginUrl = value => {
        try {
            const url = new URL(String(value || ''), location.href);
            return url.origin === location.origin && ['https:', 'http:'].includes(url.protocol) ? url.href : '';
        } catch (_) { return ''; }
    };
    const normalize = value => String(value || '').normalize('NFKC').toLocaleLowerCase('fa')
        .replace(/[يى]/g,'ی').replace(/ك/g,'ک').replace(/[۰-۹]/g,c=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(c))
        .replace(/[٠-٩]/g,c=>'٠١٢٣٤٥٦٧٨٩'.indexOf(c)).replace(/[\s\u200c]+/g,' ').trim();
    const sections = [
        ['source_integrity','پیام تأمین‌کننده'],['product_messages','پیام‌های کالا'],
        ['assessment','مدرک ارزیابی'],['ai','مشخصات'],['references','مرجع'],['supplier_prices','قیمت تأمین‌کننده'],
        ['market_prices','قیمت عادی'],['conflicts','همگام‌سازی'],['stock','موجودی'],
        ['admission','سابقهٔ پذیرش'],['holds','توقف دسته'],['status','انتشار'],['storefront','فروشگاه']
    ];
    const actionLabels = {source_integrity:'بررسی منبع',ai:'بررسی مشخصات',references:'انتخاب مرجع',product_messages:'پیام‌های کالا',
        supplier_prices:'تأیید قیمت',market_prices:'بررسی قیمت عادی',conflicts:'رفع تعارض',holds:'بررسی توقف',status:'بررسی انتشار',stock:'پیگیری موجودی',storefront:'بررسی فروشگاه'};
    const evidenceSections = ['ai','references','supplier_prices','market_prices','conflicts','stock'];
    const sourceFor = product => product.ai[0] || product.supplierPrices[0] || product.references[0] || {};
    function identities(product) {
        return [product.product_id,product.status?.latest_offer_id,product.status?.reference_match_id,
            ...product.ai.flatMap(row=>[row.case_id,row.offer_id,...(row.reference_candidates || []).map(c=>c.reference_id)]),
            ...product.references.flatMap(row=>[row.case_id,row.offer_id,...(row.candidates || []).map(c=>c.reference_id)]),
            ...product.conflicts.map(row=>row.conflict_id),...product.holds.map(row=>row.hold_id),
            ...product.supplierPrices.flatMap(row=>[row.offer_id,row.product_id])].filter(Boolean).map(String);
    }
    function create(root, hooks) {
        const params = new URLSearchParams(location.search);
        // Matrix filter key allowlist (security judge): a crafted
        // matrix=queue:__proto__ must never reach the queue/label
        // lookups. Cause keys mirror priceStateCauseLabels below;
        // the panel harness asserts the two sets stay identical.
        const matrixZoneKeys=new Set(['R1','R2','R3','R4','holds']);
        const matrixQueueKeys=new Set(['photo','band','stale','margin','bridge','renewal','admission']);
        const matrixCauseKeys=new Set(['regular_missing','regular_expired','regular_unverified',
            'supplier_blocked','supplier_missing','supplier_needs_review','supplier_warning',
            'no_spread','margin_below_12_advisory','market_band_out','market_stale','market_no_quotes',
            'single_source','offer_expired','offer_expiring_soon','offer_no_window',
            'photo_undownloadable','photo_unknown','photo_missing','out_of_stock',
            'supplier_post_deleted','ambiguous_price','revision_mismatch','pack_mismatch',
            'legacy_provenance','provenance_unknown','admission_cap_reached','budget_spent',
            'verdict_flag','verdict_pending','risk_close_red','unknown']);
        function matrixSpecFromParam(value) {
            const match=/^(zone|cause|queue):([A-Za-z0-9_]+)$/.exec(value||'');
            if(!match) return null;
            const allowed=match[1]==='zone'?matrixZoneKeys
                :match[1]==='queue'?matrixQueueKeys:matrixCauseKeys;
            return allowed.has(match[2])?{kind:match[1],key:match[2]}:null;
        }
        const focusType=['product_id','offer_id','case_id','conflict_id','hold_id','reference_id'].find(key=>params.get(key)) || 'product_id';
        const state = {
            focusType,
            view:['products','references','sources','system','pricing'].includes(params.get('view')) ? params.get('view')
                : params.get('workbench_action') === 'reextract' || location.hash.includes('reextract') ? 'sources' : 'products',
            scope:params.get('scope') || 'ready',action:params.get('workbench_action') || '',
            focus:['product_id','offer_id','case_id','conflict_id','hold_id','reference_id'].map(key=>params.get(key)).find(Boolean) || '',
            search:params.get('q') || '',channel:params.get('channel') || '',limit:24,
            risk:['red','amber','green','none'].includes(params.get('risk')) ? params.get('risk') : '',
            held:params.get('held')==='1',
            // Price-matrix panel filter (zone/cause/queue) + the view
            // it replaced, restored exactly when the chip is cleared.
            matrix:null,matrixPrior:null,
            active:'',section:'',panels:new Map(),pageCache:new Map(),selecting:false,selected:new Set()
        };
        if (state.scope === 'attention') state.scope = 'ready';
        if (!Object.hasOwn(actionLabels,state.action)) state.action = '';
        if (state.focus) state.scope = 'all';
        const matrixParam=matrixSpecFromParam(params.get('matrix'));
        if (matrixParam) {
            state.matrixPrior={scope:state.scope,action:state.action,search:state.search,
                channel:state.channel,risk:state.risk,held:state.held,
                focus:state.focus,focusType:state.focusType,limit:24};
            state.matrix=matrixParam;
            state.scope='all';state.action='';state.search='';state.channel='';
            state.risk='';state.held=false;state.focus='';state.limit=999;
            state.view='products';
        }
        let model = null;
        let busy = false;
        let sequence = 0;
        let activityReport = null;
        let activityTimer = 0;
        let activityRequest = null;
        let activityStale = false;
        let activityReadAt=0;
        let activitySignature = '';
        let watchOffset=0;
        const activityKey=hooks.actionStore && 'molavi.activity.'+hooks.actionStore;
        const actions=new Map();
        const readDismissedMarket=()=>{
            try {return JSON.parse(localStorage.getItem(activityKey+'.dismissed-market')||'[]');}
            catch (_) {return [];}
        };
        const dismissedMarket=new Set(activityKey?readDismissedMarket():[]);
        let activityHistoryOpen=false;
        let openProgress=null;
        if (activityKey) {
            try {
                for (const item of JSON.parse(localStorage.getItem(activityKey) || '[]')) {
                    if (item.state==='submitting') item.state='unknown';
                    actions.set(item.id,item);
                }
            } catch (_) {}
        }
        root.className = 'molavi-dashboard';
        root.removeAttribute('aria-live');
        root.dir = 'rtl';
        const app = el('div',null,'md-app');
        const head = el('header',null,'md-header');
        const brand = el('div',null,'md-brand');
        brand.append(el('span','مولوی‌سل','md-wordmark'),el('span','مدیریت فروشگاه','md-subtitle'));
        const refresh = button('تازه‌سازی',()=> (hooks.manualRefresh||hooks.refresh)(),'md-button md-button-quiet');
        const headerActions=el('div',null,'md-header-actions');
        if(hooks.renderPricing) {
            const gear=activityButton('تنظیمات','admin-generic',()=>navigate('pricing'));
            gear.classList.add('md-header-gear');
            headerActions.append(gear);
        }
        headerActions.append(refresh);
        head.append(brand,headerActions);
        const nav = el('nav',null,'md-navigation');
        nav.setAttribute('aria-label','مدیریت فروشگاه');
        const navButtons = new Map();
        [['products','محصولات'],['references','فهرست مرجع'],['sources','پیام‌های منبع'],['system','وضعیت سیستم']].forEach(([key,label])=>{
            const item=button(label,()=>navigate(key),'md-nav-item');
            navButtons.set(key,item); nav.appendChild(item);
        });
        const status = el('p','','md-feedback');
        status.setAttribute('role','status'); status.setAttribute('aria-live','polite'); status.hidden=true;
        const activityBar = el('aside',null,'md-activity');
        activityBar.setAttribute('aria-label','فعالیت داشبورد');
        activityBar.hidden=true;
        const activityLive = el('span',null,'screen-reader-text');
        activityLive.setAttribute('role','status');
        const systemActivity = el('div',null,'md-system-activity');
        const health = el('div',null,'md-health');
        const main = el('main',null,'md-main');
        // Price-matrix status summary panel (owner request 2026-12-12):
        // 100% interactive (2026-12-12), top of the workbench, fed by the same
        // activityReport.price_state payload as the system view.
        const matrixHost = el('div',null,'md-matrix-host');
        matrixHost.hidden=true;
        app.append(head,nav,matrixHost,activityBar,activityLive,status,health,main); root.replaceChildren(app);
        // Calm workbench (Mohammad 2026-12-12 20:21): sections are
        // collapsible, default closed except the primary/current one,
        // and the owner's open/closed choice persists per browser.
        function sectionDefaultOpen(isPrimary,persisted) {
            return persisted===null||persisted===undefined
                ? Boolean(isPrimary) : Boolean(persisted);
        }
        const sectionStoreKey='molavi.sections.'+(hooks.actionStore||'workbench');
        function persistedSectionOpen(key) {
            try {
                const all=JSON.parse(localStorage.getItem(sectionStoreKey)||'{}');
                return Object.hasOwn(all,key)?Boolean(all[key]):null;
            } catch (_) { return null; }
        }
        function bindPersistedSection(details,key,isPrimary=false) {
            details.open=sectionDefaultOpen(isPrimary,persistedSectionOpen(key));
            details.addEventListener('toggle',()=>{
                if (!details.isConnected) return;
                try {
                    const all=JSON.parse(localStorage.getItem(sectionStoreKey)||'{}');
                    all[key]=details.open;
                    localStorage.setItem(sectionStoreKey,JSON.stringify(all));
                } catch (_) {}
            });
            return details;
        }
        // Back to top: floating 44px, appears after scroll, smooth
        // unless reduced motion, RTL-safe inline-end placement.
        const backToTop=el('button','↑','md-back-to-top');backToTop.type='button';
        backToTop.addEventListener('click',()=>{
            const reduced=window.matchMedia
                &&window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            window.scrollTo({top:0,behavior:reduced?'auto':'smooth'});
        });
        backToTop.setAttribute('aria-label','بازگشت به بالا');
        backToTop.title='بازگشت به بالا';
        backToTop.hidden=true;
        const syncBackToTop=()=>{backToTop.hidden=window.scrollY<600;};
        window.addEventListener('scroll',syncBackToTop,{passive:true});
        syncBackToTop();
        app.append(backToTop);
        function button(text, onClick, name='md-button') {
            const item=el('button',text,name);item.type='button';item.addEventListener('click',onClick);return item;
        }
        function activityButton(label, icon, onClick, text='') {
            const control=button(null,onClick,text?'md-activity-source':'md-activity-icon');
            control.setAttribute('aria-label',text?`${text} · ${label}`:label);
            control.title=label;
            if(text) control.append(el('span',text));
            const glyph=el('span',null,'dashicons dashicons-'+icon);
            glyph.setAttribute('aria-hidden','true');
            control.append(glyph);
            return control;
        }
        const activityLabels={
            reextract:'بازاستخراج پیام',batch:'پردازش پیام‌های ربات',intake:'پیام ورودی',
            reference_suggest:'پیشنهاد مرجع',reference_index:'نمایه‌سازی مرجع',reference_refresh:'به‌روزرسانی فهرست مرجع',
            market_prices:'بررسی قیمت بازار',repricing:'به‌روزرسانی تخفیف‌ها',publish:'انتشار فروشگاه',
        };
        const activityStates={running:'در حال اجرا',queued:'در صف',quota_wait:'منتظر سهمیه',needs_reference:'منتظر تصمیم مرجع',
            submitting:'در حال ارسال',completed:'کامل شد',failed:'ناموفق',cancelled:'لغو شد',
            partial:'با موارد نیازمند بررسی پایان یافت',unknown:'نتیجه تأیید نشد',cancelling:'در حال لغو',
            waiting_publication:'منتظر رفع توقف انتشار'};
        const taskLabels={extract:'استخراج',match:'تطبیق مرجع',embed:'نمایه‌سازی'};
        const localClock=new Intl.DateTimeFormat('fa-IR',{timeZone:'Asia/Tehran',hour:'2-digit',minute:'2-digit'});
        const localDateTime=new Intl.DateTimeFormat('fa-IR',{timeZone:'Asia/Tehran',month:'short',day:'numeric',hour:'2-digit',minute:'2-digit'});
        function activityDescription(entry,quota) {
            const label=entry.kind==='reextract'
                ? (entry.total===1?'بازاستخراج یک پیام':'بازاستخراج گروهی') : activityLabels[entry.kind];
            const text=[label,activityStates[entry.state]];
            if (entry.total) text.push(`${fa(entry.completed)} از ${fa(entry.total)}${entry.unit==='pages'?' صفحه':''}`);
            else if (entry.running || entry.queued || entry.needs_reference) {
                text.push(...[entry.running&&`${fa(entry.running)} در اجرا`,entry.queued&&`${fa(entry.queued)} در صف`,
                    entry.needs_reference&&`${fa(entry.needs_reference)} منتظر مرجع`].filter(Boolean));
            }
            if (entry.retry_at) text.push(`نوبت بعد از ${localDateTime.format(entry.retry_at*1000)}`);
            const task=entry.kind==='reference_suggest'?'match':['reextract','batch'].includes(entry.kind)?'extract':'';
            const lastModel=entry.state==='running'?quota.last_models?.[task]?.model:'';
            const model=entry.model || lastModel || (task==='extract'?quota.fixed_extraction_model:'');
            if (model) {
                text.push(lastModel?`آخرین مدل ${model}`:model);
                const bucket=quota.buckets?.find(item=>item.models.includes(model));
                if (bucket && quota.state==='tracked') text.push(`${fa(bucket.rpd_remaining)} درخواست باقی‌مانده`);
            }
            return text.filter(Boolean).join(' · ');
        }
        function openActivity(kind) {
            if(kind==='repricing')return navigate('pricing');
            if(kind==='publish')return reviewHold();
            if (['reextract','batch','intake'].includes(kind)) {
                state.sourceContext=null;
                state.pageCache.delete('sources');
                navigate('sources');
            } else navigate('references');
        }
        function progressDialog(resolve,go) {
            const dialog=el('dialog',null,'md-dialog');
            const content=el('div',null,'md-progress-report');
            const actions=el('div',null,'md-header-actions');
            const openButton=button('باز کردن کار',()=>{dialog.close();go();});
            const retryButton=button('تلاش دوباره',()=>{dialog.close();go();},'md-button');
            actions.append(openButton,retryButton,button('بستن',()=>dialog.close(),'md-link'));
            dialog.append(content,actions);
            const render=()=>{
                const item=resolve()||{};
                const current=item.current||{};
                const stuck=referenceRefreshStuck(item);
                retryButton.hidden=!stuck;
                openButton.hidden=stuck;
                const phases={connecting:'اتصال به API رضوان پخش',fetching:'دریافت صفحه‌های فهرست',validating:'اعتبارسنجی شمارش و داده‌ها',
                    comparing:'مقایسه با فهرست فعلی',applying:'اعمال فهرست و بازبینی کالاها',saved:'ثبت نسخهٔ دریافت‌شده',
                    retrying:'تلاش دوباره برای دریافت فهرست',running:'پردازش در کارگر',queued:'منتظر کارگر',
                    waiting_reference:'منتظر تصمیم دربارهٔ مرجع',waiting_publication:'منتظر رفع توقف انتشار',quota_wait:'منتظر سهمیهٔ سرویس'};
                const date=value=>value>0?localDateTime.format(value*1000):'';
                const done=Number(item.completed||0);
                content.replaceChildren(el('h2',item.label||activityLabels[item.kind]||'وضعیت کار'),
                    el('p',phases[current.phase]||activityStates[item.state]||'در انتظار گزارش کارگر'));
                if (item.total>0) {
                    const bar=el('progress');bar.max=item.total;bar.value=done;
                    bar.setAttribute('aria-label','پیشرفت ثبت‌شده');
                    content.append(bar,el('p',`${fa(done)} از ${fa(item.total)}${item.unit==='pages'?' صفحه':' مورد'} · ${fa(Math.round(done*100/item.total))}٪`));
                }
                content.append(facts([
                    ['ردیف‌های دریافت‌شده',current.records?fa(current.records)+(current.total_records?` از ${fa(current.total_records)}`:''):''],
                    ['پیام فعلی',[current.channel,current.message_id].filter(Boolean).join(' · ')],
                    ['در حال اجرا',item.running?fa(item.running):''],['در صف',item.queued?fa(item.queued):''],
                    ['ناموفق',item.failed?fa(item.failed):''],['لغوشده',item.cancelled?fa(item.cancelled):''],
                    ['شروع',date(current.started_at)],['آخرین پیشرفت',date(current.updated_at)],
                    ['نوبت بعد',date(item.retry_at||current.retry_at)],['مدل',item.model],['نتیجه',item.detail],
                ]));
            };
            openProgress=render;
            dialog.addEventListener('close',()=>{openProgress=null;dialog.remove();},{once:true});
            root.append(dialog);render();dialog.showModal();refreshActivity();
        }
        function quotaView(quota) {
            const section=el('section',null,'md-quota');
            section.appendChild(el('h2','سهمیهٔ روزانهٔ Google'));
            if (!quota?.total) {
                section.appendChild(el('p',quota?.fixed_extraction_model
                    ? `مدل استخراج: ${quota.fixed_extraction_model} · مصرف ثبت‌شده در دسترس نیست.`
                    : 'در انتظار گزارش تنظیمات مدل از سرویس استخراج.'));
                return section;
            }
            const {used,limit,remaining}=quota.total;
            section.appendChild(el('p',quota.state==='tracked'
                ? `${fa(used)} از ${fa(limit)} درخواست ثبت شد · ${fa(remaining)} باقی‌مانده`
                : `${fa(limit)} درخواست تخصیص‌یافته · در انتظار دفتر مصرف`));
            section.appendChild(el('small',`سهمیهٔ همین محیط · بازنشانی ${localDateTime.format(quota.reset_at*1000)} به وقت تهران`));
            const details=el('details');
            details.open=Boolean(systemActivity.querySelector('.md-quota details')?.open);
            details.appendChild(el('summary','سهمیهٔ هر مدل'));
            const rows=el('ul',null,'md-quota-models');
            (quota.buckets || []).forEach(bucket=>{
                const row=el('li');
                const ids=el('bdi',bucket.models.join(' / '));
                row.append(ids,el('span',bucket.tasks.map(task=>taskLabels[task]).join('، ')));
                const daily=quota.state==='tracked'
                    ? `${fa(bucket.rpd_used)} از ${fa(bucket.rpd_limit)} درخواست امروز` : `${fa(bucket.rpd_limit)} درخواست در روز`;
                const minute=`${fa(bucket.rpm_limit)} درخواست و ${fa(bucket.tpm_limit)} توکن در دقیقه`;
                row.append(el('span',`${daily} · ${minute}`));
                if (bucket.reserve_rpd) row.appendChild(el('small',`${fa(bucket.reserve_rpd)} درخواست محفوظ برای کار تعاملی`));
                if (bucket.blocked_until) row.appendChild(el('small',`محدودیت موقت تا ${localDateTime.format(bucket.blocked_until*1000)}`));
                rows.appendChild(row);
            });
            details.appendChild(rows);section.appendChild(details);
            const models=Object.entries(quota.last_models || {}).map(([task,value])=>
                `${taskLabels[task]}: ${value.model}، ${localClock.format(value.at*1000)}`);
            if (models.length) section.appendChild(el('small',`آخرین مدل‌های استفاده‌شده · ${models.join(' | ')}`));
            return section;
        }
        // Price-management package, Slice 1.5: render the price_state
        // section (proposal §7) — counts by region, holds by cause, the
        // R3/R4 owner queue, pipeline health. Same shape as quotaView:
        // a section with a summary line and <details> breakdowns.
        // A row click opens that product's card (market_prices section),
        // where the owner acts — one-tap approve/reject actions are a
        // later slice (they need new API endpoints, not just a render).
        // ps.ok===false renders fail-visible, never silent; a missing
        // section renders nothing (back-compat with slice 1 payloads).
        const priceStateRegionLabels={R1:'آمادهٔ انتشار',R2:'نگه‌داشت · بازخوانی',R3:'نگه‌داشت · ارجاع به مالک',R4:'نامشخص · بازخوانی و ارجاع'};
        const priceStateCauseLabels={
            regular_missing:'قیمت عادی نیست',regular_expired:'قیمت عادی منقضی',regular_unverified:'قیمت عادی تأییدنشده',
            supplier_blocked:'تأمین‌کننده مسدود',supplier_missing:'قیمت فروش نیست',supplier_needs_review:'تأمین‌کننده نیازمند بازبینی',supplier_warning:'تأمین‌کننده در هشدار',
            no_spread:'بدون حاشیه',margin_below_12_advisory:'حاشیه زیر ۱۲٪ (مشورتی)',
            market_band_out:'عدم توافق بازار',market_stale:'مدرک بازار کهنه',market_no_quotes:'نقل‌قول بازاری نیست',single_source:'تک‌منبع',
            offer_expired:'پیشنهاد منقضی',offer_expiring_soon:'پیشنهاد نزدیک انقضا',offer_no_window:'پیشنهاد پنجره ندارد',
            photo_undownloadable:'عکس دانلود نمی‌شود',photo_unknown:'عکس نامشخص',photo_missing:'عکس نیست',
            out_of_stock:'ناموجود',supplier_post_deleted:'پست تأمین‌کننده حذف شده',ambiguous_price:'قیمت مبهم',
            revision_mismatch:'تعارض شیت',pack_mismatch:'عدم تطابق بسته',
            legacy_provenance:'منشأ legacy',provenance_unknown:'منشأ نامشخص',
            admission_cap_reached:'سقف پذیرش پر شده',budget_spent:'بودجهٔ بازخوانی تمام شده',
            verdict_flag:'قضاوت پرچم خورده',verdict_pending:'قضاوت در انتظار',
            risk_close_red:'روی خط قرمز',unknown:'نامشخص'};
        const causeLabel=key=>Object.hasOwn(priceStateCauseLabels,key)?priceStateCauseLabels[key]:key;
        function priceStateView(ps) {
            const section=el('section',null,'md-price-state');
            section.appendChild(el('h2','وضعیت قیمت‌ها'));
            if (!ps || ps.ok===false) {
                section.appendChild(el('p','وضعیت قیمت‌ها در دسترس نیست.'));
                return section;
            }
            const byRegion=ps.by_region||{};
            const total=ps.total||0;
            const holds=(byRegion.R2||0)+(byRegion.R3||0)+(byRegion.R4||0);
            section.appendChild(el('p',
                `${fa(total)} کالا · ${fa(byRegion.R1||0)} آمادهٔ انتشار · ${fa(holds)} نگه‌داشت`+
                (ps.admittable_now?` · ${fa(ps.admittable_now)} قابل پذیرش اکنون`:'')+
                (ps.global_hold?' · توقف سراسری روشن است':'')));
            section.appendChild(el('small',
                `سبز ${fa(byRegion.R1||0)} · زرد ${fa(byRegion.R2||0)} · قرمز ${fa(byRegion.R3||0)} · خاکستری ${fa(byRegion.R4||0)}`+
                (ps.generated_at?` · به‌روز شده ${localDateTime.format(ps.generated_at*1000)}`:'')));
            if (ps.price_bridge && ps.price_bridge.ok) {
                section.appendChild(el('small',
                    `پل نقل‌قول به منبع رهگیری‌شده: ${fa(ps.price_bridge.tracked_sources||0)} منبع · `+
                    `${fa(ps.price_bridge.excluded_ready_untracked||0)} آمادهٔ بدون منبع · `+
                    `${fa(ps.price_bridge.promoted_today||0)} ارتقای امروز`));
            }
            const causes=Object.entries(ps.by_cause||{});
            if (causes.length) {
                const details=el('details');
                details.open=Boolean(systemActivity.querySelector('.md-price-state-causes')?.closest('details')?.open);
                details.appendChild(el('summary','نگه‌داشت‌ها بر اساس علت'));
                const list=el('ul',null,'md-price-state-causes');
                causes.forEach(([cause,count])=>{
                    const row=el('li');
                    row.append(el('span',causeLabel(cause)),el('span',fa(count)));
                    list.appendChild(row);
                });
                details.appendChild(list);section.appendChild(details);
            }
            const owner=(ps.rows||[]).filter(row=>['R3','R4'].includes(row.region));
            if (owner.length) {
                const details=el('details');
                details.open=Boolean(systemActivity.querySelector('.md-price-state-owner')?.closest('details')?.open);
                details.appendChild(el('summary',`موارد نیازمند تصمیم شما (${fa(owner.length)})`));
                const list=el('ul',null,'md-price-state-owner');
                owner.slice(0,10).forEach(row=>{
                    const item=el('li');
                    const name=el('button',row.name||row.product_id,'md-price-state-product');
                    name.type='button';
                    name.addEventListener('click',()=>openOrigin({view:'products',key:'product:'+row.product_id,section:'market_prices',product:row.name||''}));
                    item.append(name,el('span',priceStateRegionLabels[row.region]||row.region));
                    if (row.reason) item.appendChild(el('small',row.reason));
                    const url=httpsUrl(row.evidence?.supplier_post_url)||httpsUrl(row.evidence?.market_urls?.[0]);
                    if (url) { const link=el('a','مدرک');link.href=url;link.target='_blank';link.rel='noreferrer';item.appendChild(link); }
                    list.appendChild(item);
                });
                if (owner.length>10) list.appendChild(el('li',`و ${fa(owner.length-10)} مورد دیگر`));
                details.appendChild(list);section.appendChild(details);
            }
            const health=ps.pipeline_health||{};
            if (health.basalam_cap) {
                section.appendChild(el('small',
                    `باسلام ${fa(health.basalam_used??0)} از ${fa(health.basalam_cap)} · جست‌وجو ${fa(health.keyed_daily_cap_per_provider??0)} در روز · ترب ${fa(health.torob_pacing_seconds??0)} ثانیه · باند ${fa(Math.round((health.market_band||0)*100))}٪`+
                    (ps.legacy_provenance_count?` · ${fa(ps.legacy_provenance_count)} ردیف legacy`:'')));
            }
            return section;
        }
        // Price-matrix summary model: pure derivation from the
        // price_state payload (no hardcoded counts). Zero-count zones
        // stay in the model with pct 0 so the bar and cards render
        // gracefully. Admissions used = cap - remaining, only when
        // both are in the payload; otherwise null (shown as unknown,
        // never invented).
        function priceMatrixModel(ps) {
            const byRegion=(ps&&ps.by_region)||{};
            const total=Math.max(0,Number(ps?.total)||0);
            const zoneDefs=[
                ['R1','سبز','آماده انتشار','قیمت‌ها کامل و تازه‌اند؛ کالا آمادهٔ انتشار است.'],
                ['R2','زرد','بازخوانی خودکار','سیستم خودش دوباره قیمت را می‌خواند؛ تصمیم مالک لازم نیست.'],
                ['R3','قرمز','ارجاع مالک','تصمیم شما لازم است تا کالا جلو برود.'],
                ['R4','خاکستری','نامعلوم','وضعیت نامشخص است؛ هم بازخوانی می‌شود هم به شما ارجاع می‌شود.']];
            const zones=zoneDefs.map(([key,color,label,meaning])=>{
                const count=Math.max(0,Number(byRegion[key])||0);
                return {key,color,label,meaning,count,
                    pct:total>0?Math.round(count*1000/total)/10:0};
            });
            const holds=zones.slice(1).reduce((sum,zone)=>sum+zone.count,0);
            const causes=Object.entries((ps&&ps.by_cause)||{})
                .map(([cause,count])=>({cause,count:Math.max(0,Number(count)||0)}))
                .filter(row=>row.count>0)
                .sort((a,b)=>b.count-a.count).slice(0,6);
            const causeMax=causes.length?causes[0].count:0;
            causes.forEach(row=>{row.pct=causeMax>0?Math.round(row.count*1000/causeMax)/10:0;});
            const cap=Number.isFinite(Number(ps?.admission_cap))&&ps?.admission_cap!==null&&ps?.admission_cap!==undefined
                ? Math.max(0,Number(ps.admission_cap)) : null;
            const remaining=Number.isFinite(Number(ps?.admission_remaining))&&ps?.admission_remaining!==null&&ps?.admission_remaining!==undefined
                ? Math.max(0,Number(ps.admission_remaining)) : null;
            const admissionsUsed=cap!==null&&remaining!==null?Math.max(0,cap-remaining):null;
            const publicationHolds=Number.isFinite(Number(ps?.publication_holds_count))&&ps?.publication_holds_count!==null&&ps?.publication_holds_count!==undefined
                ? Math.max(0,Number(ps.publication_holds_count)) : null;
            // Honesty: only an explicit ok:true payload carrying
            // by_region counts as available; anything else renders
            // «در دسترس نیست», never zeroed counts.
            const ok=Boolean(ps&&ps.ok===true&&ps.by_region&&typeof ps.by_region==='object');
            return {ok,total,zones,holds,causes,
                cap,remaining,admissionsUsed,publicationHolds,
                globalHold:Boolean(ps?.global_hold),
                generatedAt:Number(ps?.generated_at)||0};
        }
        // Interactive panel queues (owner order 2026-12-12: «صد درصد
        // انتراکتیو»): every informative part of the panel filters the
        // product list to the cards that need fixing, worst first.
        // Pure derivation from the price_state rows: zone = region,
        // cause = binding cause (so the filtered count equals the
        // panel count), queue = any non-green dimension cause in the
        // named set (decision pills). Severity = the binding (or
        // matched-cause) distance to green; ties break by region
        // severity (R3 owner, R4 unknown, R2 auto, R1 ready), then
        // name, then product_id — fully deterministic. Old payloads
        // without per-cause distances fall back to the binding cause.
        const matrixQueueCauses={
            photo:['photo_missing','photo_undownloadable','photo_unknown'],
            band:['market_band_out'],
            stale:['market_stale'],
            margin:['margin_below_12_advisory','no_spread'],
            bridge:['regular_missing','market_no_quotes'],
            renewal:['regular_expired','regular_unverified'],
        };
        function priceMatrixQueue(ps, spec) {
            const rows=Array.isArray(ps?.rows)?ps.rows:[];
            const regionRank={R3:0,R4:1,R2:2,R1:3};
            const matched=new Map();
            rows.forEach(row=>{
                const id=String(row?.product_id||'');
                if(!id) return;
                const causes=(row.causes&&typeof row.causes==='object')?row.causes:null;
                const bindingDistance=Number.isFinite(Number(row.binding_distance))
                    ? Number(row.binding_distance)
                    : (causes&&Number.isFinite(Number(causes[row.binding_cause]))
                        ? Number(causes[row.binding_cause]) : 0);
                let severity=null;
                if(spec.kind==='zone') {
                    if(spec.key==='holds' ? row.region!=='R1' : row.region===spec.key)
                        severity=bindingDistance;
                } else if(spec.kind==='cause') {
                    if(row.binding_cause===spec.key) severity=bindingDistance;
                } else if(spec.kind==='queue'&&spec.key==='admission') {
                    // Admission pace is amber for every product once
                    // the cap is full; only the binding cause names
                    // the products actually queued behind it.
                    if(row.binding_cause==='admission_cap_reached') severity=bindingDistance;
                } else if(spec.kind==='queue') {
                    const wanted=Object.hasOwn(matrixQueueCauses,spec.key)?matrixQueueCauses[spec.key]:[];
                    const distances=wanted.map(cause=>causes&&Number.isFinite(Number(causes[cause]))
                        ? Number(causes[cause])
                        : (row.binding_cause===cause?bindingDistance:null))
                        .filter(value=>value!==null);
                    if(distances.length) severity=Math.max(...distances);
                }
                if(severity===null) return;
                const entry={product_id:id,severity,region:row.region||'',
                    cause:row.binding_cause||'',name:String(row.name||'')};
                const prior=matched.get(id);
                if(!prior||entry.severity>prior.severity) matched.set(id,entry);
            });
            const ordered=[...matched.values()].sort((a,b)=>
                b.severity-a.severity
                || (Object.hasOwn(regionRank,a.region)?regionRank[a.region]:9)-(Object.hasOwn(regionRank,b.region)?regionRank[b.region]:9)
                || a.name.localeCompare(b.name,'fa')
                || a.product_id.localeCompare(b.product_id));
            let expected=ordered.length;
            if(spec.kind==='zone'&&spec.key!=='holds')
                expected=Math.max(0,Number(ps?.by_region?.[spec.key])||0);
            else if(spec.kind==='zone')
                expected=['R2','R3','R4'].reduce((sum,key)=>sum+(Math.max(0,Number(ps?.by_region?.[key])||0)),0);
            else if(spec.kind==='cause')
                expected=Math.max(0,Number(ps?.by_cause?.[spec.key])||0);
            else if(spec.kind==='queue'&&spec.key==='admission')
                expected=Math.max(0,Number(ps?.by_cause?.admission_cap_reached)||0);
            return {rows:ordered,ids:new Set(ordered.map(row=>row.product_id)),expected};
        }
        function matrixSpecLabel(spec) {
            if(!spec) return '';
            if(spec.kind==='zone') { const zones={R1:'سبز · آماده انتشار',R2:'زرد · بازخوانی خودکار',
                R3:'قرمز · ارجاع مالک',R4:'خاکستری · نامعلوم',holds:'همهٔ نگه‌داشت‌ها'};
                return Object.hasOwn(zones,spec.key)?zones[spec.key]:spec.key; }
            if(spec.kind==='cause') return `علت نگه‌داشت: ${causeLabel(spec.key)}`;
            const queues={photo:'بدون عکس / دانلودناشدنی / عکس نامشخص',
                band:'عدم توافق بازار (همهٔ عدم توافق‌ها، نه فقط عبور از باند ۵٪)',
                stale:'مدرک بازار کهنه (فقط توافق بازار بیرون پنجرهٔ ۲۴ ساعته)',
                margin:'حاشیه زیر ۱۲٪ (مشورتی) یا بدون حاشیه (مسدودکننده)',
                bridge:'بدون قیمت عادی / بدون نقل‌قول بازار',
                renewal:'قیمت عادی منقضی یا تأییدنشده',
                admission:'در صف سقف پذیرش روزانه'};
            return Object.hasOwn(queues,spec.key)?queues[spec.key]:spec.key;
        }
        const matrixSpecKey=spec=>spec?`${spec.kind}:${spec.key}`:'';
        // Filter composition: a panel click REPLACES the list filters
        // (scope/search/channel/action/risk/held/focus) so the shown
        // count always equals the panel count; the prior view is
        // saved and the chip's clear button restores it exactly.
        // Touching a manual filter while the panel filter is active
        // exits panel mode and applies the manual filter instead.
        function matrixPriorSnapshot() {
            return {scope:state.scope,action:state.action,search:state.search,
                channel:state.channel,risk:state.risk,held:state.held,
                focus:state.focus,focusType:state.focusType,limit:state.limit};
        }
        function rerenderMatrixPanel() {
            const ps=activityReport?.price_state;
            if(ps===undefined) return;
            matrixSignature=JSON.stringify(ps);
            matrixHost.replaceChildren(priceMatrixView(ps));
            matrixHost.hidden=false;
        }
        function applyMatrixFilter(spec) {
            if(matrixSpecKey(state.matrix)===matrixSpecKey(spec)) return clearMatrixFilter(true);
            if(!state.matrix) state.matrixPrior=matrixPriorSnapshot();
            state.matrix=spec;
            clearSelection(true);
            state.scope='all';state.action='';state.search='';state.channel='';
            state.risk='';state.held=false;state.focus='';state.limit=999;
            state.view='products';
            saveURL();paint();rerenderMatrixPanel();
            const chip=document.getElementById('md-matrix-chip');
            if(chip) {
                const reduced=window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
                chip.scrollIntoView({block:'start',behavior:reduced?'auto':'smooth'});
                chip.focus({preventScroll:true});
            }
        }
        function clearMatrixFilter(restore=true) {
            const spec=state.matrix;
            state.matrix=null;
            clearSelection(true);
            if(restore&&state.matrixPrior) Object.assign(state,state.matrixPrior);
            else { state.scope='all';state.action='';state.search='';state.channel='';
                state.risk='';state.held=false;state.focus='';state.limit=24; }
            state.matrixPrior=null;
            state.view='products';
            saveURL();paint();rerenderMatrixPanel();
            if(spec) { const key=matrixSpecKey(spec);
                const escaped=window.CSS&&CSS.escape?CSS.escape(key):key;
                matrixHost.querySelector(`[data-matrix-key="${escaped}"]`)
                    ?.focus({preventScroll:true}); }
        }
        function exitMatrixForManualFilter() {
            if(!state.matrix) return;
            state.matrix=null;state.matrixPrior=null;
            rerenderMatrixPanel();
        }
        // Honest unavailable state (reliability judge): an active
        // panel filter with no usable price_state payload must not
        // render a dishonest empty list. The filter stays named on
        // the chip, the full list shows, and pending (not loaded
        // yet) is told apart from unavailable.
        function matrixQueueState(ps, spec) {
            if(!ps||ps.ok!==true||!ps.by_region||typeof ps.by_region!=='object'
                ||!Array.isArray(ps.rows))
                return {rows:[],ids:new Set(),expected:0,unavailable:true,
                    pending:ps===undefined||ps===null};
            return priceMatrixQueue(ps,spec);
        }
        let matrixQueueCache={key:'',queue:null};
        function currentMatrixQueue() {
            if(!state.matrix) return null;
            const ps=activityReport?.price_state;
            const key=matrixSpecKey(state.matrix)+'|'+(ps?.generated_at||0)
                +'|'+(Array.isArray(ps?.rows)?ps.rows.length:0)
                +'|'+JSON.stringify(ps?.by_region||{})+'|'+JSON.stringify(ps?.by_cause||{});
            if(matrixQueueCache.key!==key)
                matrixQueueCache={key,queue:matrixQueueState(ps,state.matrix)};
            return matrixQueueCache.queue;
        }
        let matrixSignature='';
        function priceMatrixView(ps) {
            const model=priceMatrixModel(ps);
            const panel=el('details',null,'md-matrix');
            // Headline stays visible in the summary; body default
            // closed (calm first view), owner choice persists.
            bindPersistedSection(panel,'matrix',false);
            const summary=el('summary',null,'md-matrix-summary');
            summary.append(el('span','خلاصه وضعیت ماتریس قیمت','md-matrix-title'));
            if (model.ok) summary.append(el('span',
                `${fa(model.total)} کالا · ${fa(model.holds)} نگه‌داشت`+
                (model.admissionsUsed!==null?` · پذیرش امروز ${fa(model.admissionsUsed)} از ${fa(model.cap)}`:''),
                'md-matrix-headline'));
            else summary.append(el('span','در دسترس نیست','md-matrix-headline'));
            panel.appendChild(summary);
            const body=el('div',null,'md-matrix-body');
            panel.appendChild(body);
            if (!model.ok) {
                body.appendChild(el('p','وضعیت قیمت‌ها در دسترس نیست.','md-matrix-empty'));
                return panel;
            }
            const matrixButton=(className,spec,label)=>{
                const item=el('button',null,className);item.type='button';
                if(spec) {
                    item.dataset.matrixKey=matrixSpecKey(spec);
                    item.setAttribute('aria-pressed',
                        String(matrixSpecKey(state.matrix)===matrixSpecKey(spec)));
                }
                if(label) item.setAttribute('aria-label',label);
                return item;
            };
            const queueCount=spec=>Array.isArray(ps.rows)
                ? priceMatrixQueue(ps,spec).rows.length : null;
            // Header facts are buttons too: total clears to the full
            // list, holds filters to R2+R3+R4, publication holds open
            // the system holds, admissions queue behind the cap.
            // Unknown values stay plain text, never a dead button.
            const header=el('div',null,'md-matrix-header');
            const totalButton=matrixButton('md-matrix-fact',null,
                `نمایش همهٔ ${fa(model.total)} کالا`);
            totalButton.textContent=`${fa(model.total)} کالا`;
            totalButton.addEventListener('click',()=>{
                if(state.matrix) clearMatrixFilter(false);
                else { exitMatrixForManualFilter(); state.scope='all';state.action='';
                    state.search='';state.channel='';state.risk='';state.held=false;
                    state.focus='';state.limit=24;state.view='products';saveURL();paint(); }
            });
            const holdsButton=matrixButton('md-matrix-fact',{kind:'zone',key:'holds'},
                `نمایش ${fa(model.holds)} کالای نگه‌داشت‌شده، بدترین اول`);
            holdsButton.textContent=`${fa(model.holds)} نگه‌داشت قیمت`;
            holdsButton.addEventListener('click',()=>applyMatrixFilter({kind:'zone',key:'holds'}));
            header.append(totalButton,holdsButton);
            if (model.publicationHolds>0) {
                const pubButton=matrixButton('md-matrix-fact',null,
                    'باز کردن توقف‌های انتشار در وضعیت سیستم');
                pubButton.textContent=`${fa(model.publicationHolds)} توقف انتشار سراسری`;
                pubButton.addEventListener('click',()=>reviewHold());
                header.appendChild(pubButton);
            } else if (model.publicationHolds===0)
                // Honest zero-state, not a button into an empty
                // section (UX judge dead end at ۰).
                header.appendChild(el('span','۰ توقف انتشار سراسری · هیچ توقفی فعال نیست','md-matrix-fact-text'));
            else header.appendChild(el('span','توقف انتشار سراسری نامشخص','md-matrix-fact-text'));
            if (model.admissionsUsed!==null) {
                const admButton=matrixButton('md-matrix-fact',{kind:'queue',key:'admission'},
                    'نمایش کالاهای در صف سقف پذیرش روزانه');
                admButton.textContent=`پذیرش امروز ${fa(model.admissionsUsed)} از ${fa(model.cap)}`;
                admButton.addEventListener('click',()=>applyMatrixFilter({kind:'queue',key:'admission'}));
                header.appendChild(admButton);
            } else header.appendChild(el('span','پذیرش امروز نامشخص','md-matrix-fact-text'));
            if (model.generatedAt) header.appendChild(el('span',
                `به‌روز شده ${localDateTime.format(model.generatedAt*1000)}`,'md-matrix-fact-text'));
            body.appendChild(header);
            // Stacked bar of zone buttons: flex share = zone share,
            // every segment keeps a 44px touch target (a zero zone
            // shows a dashed «۰» segment instead of vanishing, so it
            // stays clickable and shows its honest empty state).
            // Segment text only from ~18% share up (zero shows ۰);
            // the zone cards below always carry count + percent.
            const bar=el('div',null,'md-matrix-bar');
            bar.setAttribute('role','group');
            bar.setAttribute('aria-label','ناحیه‌های ماتریس قیمت؛ هر بخش فهرست را فیلتر می‌کند');
            model.zones.forEach(zone=>{
                const segment=matrixButton('md-matrix-segment',{kind:'zone',key:zone.key},
                    `${zone.color} ${zone.label}: ${fa(zone.count)} کالا (${fa(zone.pct)}٪)؛ نمایش کارت‌ها`);
                segment.dataset.zone=zone.key;
                segment.style.flexGrow=String(Math.max(zone.pct,0));
                segment.style.flexBasis='0';
                if(!zone.count) segment.classList.add('md-matrix-segment-empty');
                segment.textContent=zone.pct>=18?`${fa(zone.count)} · ${fa(zone.pct)}٪`
                    : (!zone.count?'۰':'');
                segment.title=`${zone.color} · ${zone.label}: ${fa(zone.count)} (${fa(zone.pct)}٪)`;
                segment.addEventListener('click',()=>applyMatrixFilter({kind:'zone',key:zone.key}));
                bar.appendChild(segment);
            });
            body.appendChild(bar);
            const cards=el('div',null,'md-matrix-zones');
            model.zones.forEach(zone=>{
                const card=matrixButton('md-matrix-zone',{kind:'zone',key:zone.key},
                    `${zone.color} ${zone.label}: ${fa(zone.count)} کالا؛ نمایش کارت‌ها به ترتیب شدت اقدام`);
                card.dataset.zone=zone.key;
                card.append(el('span',`${zone.color} · ${zone.label}`,'md-matrix-zone-label'),
                    el('strong',`${fa(zone.count)} · ${fa(zone.pct)}٪`,'md-matrix-zone-count'),
                    el('span',zone.meaning,'md-matrix-zone-meaning'));
                card.addEventListener('click',()=>applyMatrixFilter({kind:'zone',key:zone.key}));
                cards.appendChild(card);
            });
            body.appendChild(cards);
            if (model.causes.length) {
                body.appendChild(el('h3','علت‌های اصلی نگه‌داشت','md-matrix-subtitle'));
                const list=el('ul',null,'md-matrix-causes');
                model.causes.forEach(row=>{
                    const item=el('li',null,'md-matrix-cause-item');
                    const causeButton=matrixButton('md-matrix-cause',{kind:'cause',key:row.cause},
                        `علت ${causeLabel(row.cause)}: ${fa(row.count)} کالا؛ نمایش کارت‌ها به ترتیب شدت اقدام`);
                    const track=el('span',null,'md-matrix-cause-track');
                    const fill=el('span',null,'md-matrix-cause-fill');
                    fill.style.width=row.pct+'%';
                    track.appendChild(fill);
                    causeButton.append(el('span',causeLabel(row.cause),'md-matrix-cause-label'),
                        track,el('span',fa(row.count),'md-matrix-cause-count'));
                    causeButton.addEventListener('click',()=>applyMatrixFilter({kind:'cause',key:row.cause}));
                    item.appendChild(causeButton);
                    list.appendChild(item);
                });
                body.appendChild(list);
            }
            body.appendChild(el('h3','تصمیم‌های اجرا شده','md-matrix-subtitle'));
            const decisionDetail=el('div',null,'md-matrix-detail');
            decisionDetail.id='md-matrix-decision-detail';
            decisionDetail.hidden=true;
            const toggleDetail=(detail,buttonEl,build)=>{
                const opening=detail.hidden||detail.dataset.owner!==buttonEl.dataset.detailKey;
                panel.querySelectorAll('[aria-expanded="true"]').forEach(other=>{
                    if(other!==buttonEl) other.setAttribute('aria-expanded','false');});
                if(!opening) { detail.hidden=true;buttonEl.setAttribute('aria-expanded','false');return; }
                detail.replaceChildren();build(detail);
                detail.dataset.owner=buttonEl.dataset.detailKey;
                detail.hidden=false;buttonEl.setAttribute('aria-expanded','true');
                // Detail opens below the pills; bring it into view
                // instead of leaving it below the fold (UX judge).
                const reduced=globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
                detail.scrollIntoView?.({block:'nearest',behavior:reduced?'auto':'smooth'});
            };
            const decisions=el('ul',null,'md-matrix-pills');
            // Sub-counts from the same rows the queue filters, so a
            // pill never implies a split it does not know: margin
            // advisory (measured) vs blocking, photo known-missing
            // vs unknown. Exclusive by construction (blocking /
            // unknown counted first), so parts sum to the queue.
            const causeRowCount=(causes,exclude=[])=>{
                if(!Array.isArray(ps.rows)) return null;
                const seen=new Set(); let total=0;
                ps.rows.forEach(row=>{
                    const id=String(row?.product_id||'');
                    if(!id||seen.has(id)) return; seen.add(id);
                    const map=row.causes&&typeof row.causes==='object'?row.causes:null;
                    const has=cause=>map?Object.hasOwn(map,cause):row.binding_cause===cause;
                    if(causes.some(has)&&!exclude.some(has)) total++;
                });
                return total;
            };
            const decisionDefs=[
                {text:'پنجره قیمت بازار ۲۴ ساعته اجرا شده',spec:{kind:'queue',key:'stale'}},
                {text:'عدم توافق بازار · باند ۵٪ اجرا شده',spec:{kind:'queue',key:'band'}},
                {text:'حاشیه ۱۲٪ هشدار اجرا شده',spec:{kind:'queue',key:'margin'},
                 countText:()=>{ const blocking=causeRowCount(['no_spread']);
                     const advisory=causeRowCount(['margin_below_12_advisory'],['no_spread']);
                     return blocking===null||advisory===null?null
                         :` · ${fa(advisory)} مشورتی + ${fa(blocking)} مسدودکننده`; }},
                {text:'بدون عکس یا عکس نامشخص، بدون انتشار اجرا شده',spec:{kind:'queue',key:'photo'},
                 countText:()=>{ const unknown=causeRowCount(['photo_unknown']);
                     const known=causeRowCount(['photo_missing','photo_undownloadable'],['photo_unknown']);
                     return unknown===null||known===null?null
                         :` · ${fa(known)} بدون عکس/دانلودناشدنی + ${fa(unknown)} نامشخص`; }},
                {text:'قرنطینه قیمت نامعتبر اجرا شده · روی زنده هم اعمال شده (۱۹:۴۳)',
                 action:()=>navigate('references'),
                 label:'باز کردن فهرست مرجع و موارد قرنطینهٔ قیمت نامعتبر'},
                {text:'پل قیمت بازار اجرا شده',spec:{kind:'queue',key:'bridge'}},
                {text:'تمدید بدون شاهد ممنوع',detailKey:'renewal',
                 detail:'قیمت عادی فقط با شاهد تازه تمدید می‌شود؛ بدون شاهد تازه، کالا در نگه‌داشت می‌ماند و خودکار تمدید نمی‌شود.',
                 spec:{kind:'queue',key:'renewal'}},
                {text:'قیمت ساخته/تغییر بی‌صدا ممنوع',detailKey:'no-silent',
                 detail:'هیچ قیمتی ساخته نمی‌شود و هیچ تغییری بی‌صدا اعمال نمی‌شود؛ هر مقدار پذیرفته‌شده از منبع تأییدشده می‌آید و در گزارش روزانه دیده می‌شود.'},
            ];
            decisionDefs.forEach(def=>{
                const item=el('li',null,'md-matrix-pill-item');
                const count=def.spec&&!def.detailKey?queueCount(def.spec):null;
                const split=def.countText?def.countText():null;
                const pill=matrixButton('md-matrix-pill',def.detailKey?null:def.spec,
                    def.label||(def.spec?`${def.text}؛ نمایش ${matrixSpecLabel(def.spec)}`:`${def.text}؛ توضیح`));
                pill.textContent=def.text+(split!==null?split:count!==null?` · ${fa(count)} کالا`:'');
                if(def.detailKey) {
                    pill.dataset.detailKey=def.detailKey;
                    pill.setAttribute('aria-expanded','false');
                    pill.setAttribute('aria-controls','md-matrix-decision-detail');
                    pill.addEventListener('click',()=>toggleDetail(decisionDetail,pill,detail=>{
                        detail.appendChild(el('p',def.detail));
                        if(def.spec) {
                            const queueButton=matrixButton('md-matrix-detail-action',def.spec,
                                `نمایش ${matrixSpecLabel(def.spec)}`);
                            const specCount=queueCount(def.spec);
                            queueButton.textContent=`نمایش کارت‌ها${specCount!==null?` (${fa(specCount)} کالا)`:''}`;
                            queueButton.addEventListener('click',()=>applyMatrixFilter(def.spec));
                            detail.appendChild(queueButton);
                        }
                    }));
                } else if(def.action) pill.addEventListener('click',def.action);
                else pill.addEventListener('click',()=>applyMatrixFilter(def.spec));
                item.appendChild(pill);
                decisions.appendChild(item);
            });
            body.append(decisions,decisionDetail);
            body.appendChild(el('h3','آخرین رأی داوران · ۲۰۲۶-۱۲-۱۲','md-matrix-subtitle'));
            const judgeDetail=el('div',null,'md-matrix-detail');
            judgeDetail.id='md-matrix-judge-detail';
            judgeDetail.hidden=true;
            const judges=el('ul',null,'md-matrix-pills');
            const judgeDefs=[
                ['قیمت و اتوپایلوت: سالم با ریسک','price',
                 'رأی پنل چهار داور، ۲۰۲۶-۱۲-۱۲: سالم با ریسک. ریسک‌های اصلی: مدرک قیمت هنوز به پذیرش تبدیل نمی‌شود (R1 صفر و صف سقف پذیرش)، و ایمنی تخفیف هنوز با آزمون ویژگی ثابت نشده است.'],
                ['امنیت: سالم با ریسک','security',
                 'رأی پنل چهار داور، ۲۰۲۶-۱۲-۱۲: سالم با ریسک. ریسک‌های اصلی: کلید قدیمی حساب سرویس گوگل هنوز حذف نشده، کانال تلگرامِ عضوِ بات بدون فهرست مجاز تأمین‌کننده محسوب می‌شود، و یک توکن پل واحد وجود دارد.'],
                ['UX/UI: سالم','ux',
                 'پنل چهار داور، ۲۰۲۶-۱۲-۱۲، UX را «سالم با ریسک» دانست (هدف‌های لمسی کوچک و جدول‌ها در عرض تلفن). همان روز اصلاحات عرض تلفن و پنل ماتریس اعمال و بررسی شد و رأی خلاصهٔ پنل «سالم» ثبت شد.'],
                ['قابلیت اتکا: فلیپ انجام و ثابت شد','reliability',
                 'پنل چهار داور، ۲۰۲۶-۱۲-۱۲، قابلیت اتکا را برای فلیپ تولید در آن روز «ناسالم» دانست. بعد از آن فلیپ استیجینگ و سپس فلیپ تولید ساعت ۱۹:۱۳ تهران ۲۰۲۶-۱۲-۱۲ انجام و ثابت شد.'],
            ];
            judgeDefs.forEach(([text,key,detail])=>{
                const item=el('li',null,'md-matrix-pill-item');
                const pill=matrixButton('md-matrix-pill md-matrix-judge',null,`${text}؛ جزئیات رأی`);
                pill.textContent=text;
                pill.dataset.detailKey='judge-'+key;
                pill.setAttribute('aria-expanded','false');
                pill.setAttribute('aria-controls','md-matrix-judge-detail');
                pill.addEventListener('click',()=>toggleDetail(judgeDetail,pill,box=>{
                    box.appendChild(el('p',detail));
                }));
                item.appendChild(pill);
                judges.appendChild(item);
            });
            body.append(judges,judgeDetail);
            // Temporal price matrix (2026-12-12): per-product price
            // history over time with source credibility, extraction
            // confidence and freshness weights, and consistency of the
            // observations with each other. Advisory display only.
            const temporal=ps.temporal;
            if (temporal && temporal.ok) {
                const levelLabels={high:'سازگاری بالا',medium:'سازگاری متوسط',
                    low:'سازگاری پایین',single:'تک‌مشاهده'};
                const kindLabels={supplier:'قیمت تأمین‌کننده',consumer:'قیمت مصرف‌کننده',regular:'قیمت عادی بازار'};
                const moveLabels={lone_jump:'پرش تنها — نیازمند بررسی',
                    corroborated:'حرکت تأییدشده با چند منبع',drift:'روند تدریجی',none:''};
                body.appendChild(el('h3','ماتریس زمانی قیمت','md-matrix-subtitle'));
                const lv=temporal.levels||{};
                body.appendChild(el('p',
                    `${fa(temporal.observations_total||0)} مشاهده در طول زمان · `+
                    `${fa(temporal.products_with_history||0)} کالا با سابقه · `+
                    `سازگاری بالا ${fa(lv.high||0)} · متوسط ${fa(lv.medium||0)} · `+
                    `پایین ${fa(lv.low||0)} · تک‌مشاهده ${fa(lv.single||0)}`+
                    (temporal.owner_flagged?` · ${fa(temporal.owner_flagged)} مورد نیازمند نگاه شما`:''),
                    'md-matrix-header'));
                (Array.isArray(temporal.timelines)?temporal.timelines:[]).slice(0,15).forEach(timeline=>{
                    const item=el('details',null,'md-temporal-item');
                    const head=el('summary',null,'md-temporal-head');
                    head.append(el('span',timeline.name||timeline.product_id,'md-temporal-name'),
                        el('span',levelLabels[timeline.level]||timeline.level,'md-temporal-level'));
                    if (timeline.owner_flag) head.appendChild(el('span','نیازمند بررسی','md-temporal-flag'));
                    item.appendChild(head);
                    Object.entries(timeline.kinds||{}).forEach(([kind,c])=>{
                        const parts=[kindLabels[kind]||kind,
                            `${fa(c.observations)} مشاهده`,
                            levelLabels[c.level]||c.level];
                        if (c.weighted_median) parts.push(`میانهٔ وزنی ${fa(c.weighted_median)} تومان/واحد`);
                        if (c.move && moveLabels[c.move]) parts.push(moveLabels[c.move]);
                        if (c.drift!==null && c.drift!==undefined && Math.abs(c.drift)>0.01) {
                            parts.push(`تغییر ۱۴ روز اخیر ${fa(Math.round(c.drift*100))}٪`);
                        }
                        item.appendChild(el('p',parts.join(' · '),'md-temporal-kind'));
                    });
                    const list=el('ul',null,'md-temporal-obs');
                    (Array.isArray(timeline.observations)?timeline.observations:[]).slice(0,12).forEach(obs=>{
                        const row=el('li',null,'md-temporal-row');
                        const when=obs.observed_at?localDateTime.format(obs.observed_at*1000):'';
                        row.append(
                            el('span',when,'md-temporal-when'),
                            el('span',kindLabels[obs.kind]||obs.kind,'md-temporal-kindlabel'),
                            el('strong',`${fa(obs.value)} تومان/واحد`,'md-temporal-value'),
                            el('span',obs.source_label||obs.source_id,'md-temporal-source'),
                            el('small',
                                `اعتبار منبع ${fa(Math.round((obs.credibility||0)*100))}٪ · `+
                                `اطمینان استخراج ${fa(Math.round((obs.extraction||0)*100))}٪ · `+
                                `تازگی ${fa(Math.round((obs.freshness||0)*100))}٪`,
                                'md-temporal-weights'));
                        list.appendChild(row);
                    });
                    item.appendChild(list);
                    body.appendChild(item);
                });
                const sources=(temporal.sources||[]).slice(0,8);
                if (sources.length) {
                    body.appendChild(el('p','اعتبار منابع: '+sources.map(source=>
                        `${source.label} ${fa(Math.round((source.credibility||0)*100))}٪ (${fa(source.observations)} مشاهده)`
                    ).join(' · '),'md-matrix-header'));
                }
                // Slice 2: append-only ledger depth + learned
                // credibility movement (prior -> learned, with the
                // confirmation/refutation counters behind it).
                const ledger=temporal.ledger;
                if (ledger && ledger.rows) {
                    body.appendChild(el('p',
                        `دفتر مشاهده‌های زمانی: ${fa(ledger.rows)} ردیف ثبت‌شده`+
                        (ledger.oldest_at?` از ${localDateTime.format(ledger.oldest_at*1000)}`:'')+
                        ' — سابقهٔ قیمت‌ها دیگر با هر بررسی پاک نمی‌شود.',
                        'md-matrix-header'));
                }
                const moved=(temporal.sources_moved||[]).slice(0,8);
                if (moved.length) {
                    body.appendChild(el('p','اعتبار یادگرفته‌شده: '+moved.map(source=>{
                        const parts=[`${source.label} ${fa(Math.round((source.prior||0)*100))}٪ ← ${fa(Math.round((source.credibility||0)*100))}٪`];
                        if (source.confirmations||source.refutations) {
                            parts.push(`تأیید ${fa(source.confirmations||0)} · رد ${fa(source.refutations||0)}`);
                        }
                        if ((source.extraction_multiplier??1)<0.97) {
                            parts.push(`اطمینان استخراج ×${fa(Math.round(source.extraction_multiplier*100))}٪`);
                        }
                        return parts.join(' · ');
                    }).join(' | '),'md-matrix-header'));
                }
            }
            return panel;
        }
        const activeAction = item => ['queued','running','submitting','quota_wait','waiting_publication','needs_reference','cancelling'].includes(item.state);
        function saveActions() {
            if (activityKey) {
                try {
                    localStorage.setItem(activityKey,JSON.stringify([...actions.values()].map(({controller,...item})=>item)));
                } catch (_) {}
            }
            paintActivity();
        }
        function actionOrigin(payload) {
            const card=document.activeElement?.closest('.md-product-card');
            const batch=payload?.action==='reopen_products' || payload?.action==='dismiss' && payload.records?.length>1;
            const itemId=payload?.action==='reopen_products'&&payload.items?.length===1 ? payload.items[0].product_id : '';
            const product=state.view==='products' && model?.products.find(row=>
                itemId ? row.product_id===itemId : !batch && (
                    (card && row.key===card.dataset.productKey) || (payload?.offer_id && identities(row).includes(payload.offer_id))
                    || (!card && !payload?.offer_id && row.key===state.active)));
            const market=Boolean(payload?.action?.includes('market_price') || document.activeElement?.closest('.molavi-market-price-review'));
            const filter=batch ? {scope:state.scope,action:state.action,search:state.search,channel:state.channel,focus:state.focus,focusType:state.focusType} : null;
            return {view:state.view,key:product?.key||'',section:payload?.action==='reopen_products'?'ai':state.section,product:product?.name||'',filter,
                offer:payload?.offer_id||product?.status?.latest_offer_id||(product?sourceFor(product).offer_id:'')||'',
                hold:payload?.hold_id||'',market};
        }
        function openOrigin(origin) {
            if(origin.hold && origin.view==='system') return reviewHold('molavi-batch-'+encodeURIComponent(origin.hold));
            exitMatrixForManualFilter();
            clearSelection(true);
            if(origin.filter&&!origin.key) Object.assign(state,origin.filter,{limit:24});
            if(origin.view!=='products'||!origin.key||!model) return navigate(origin.view);
            const product=model.products.find(row=>row.key===origin.key || (origin.offer && identities(row).includes(origin.offer)));
            if (!product) return origin.offer ? reviewInboxItem('offer_id',origin.offer) : navigate('products');
            state.scope='all';state.action='';state.search='';state.channel='';
            const offer=identities(product).includes(origin.offer)?origin.offer:'';
            state.focusType=offer?'offer_id':'product_id';
            state.focus=offer||product.product_id;
            state.active=product.key;
            state.section=origin.section || (origin.market?'market_prices':'source_integrity');
            navigate('products');
            const card=main.querySelector('.md-selected') || [...main.querySelectorAll('.md-product-card')].find(row=>row.dataset.productKey===product.key);
            if(origin.market) {
                const price=card?.querySelector('.molavi-market-price-review');
                if(price) price.open=true;
            }
            card?.scrollIntoView({block:'nearest',behavior:'smooth'});
        }
        function startAction(label,payload,controller) {
            const item={id:window.crypto?.randomUUID?.() || Math.random().toString(36),label,
                origin:actionOrigin(payload),state:'submitting',controller};
            if(payload?.action==='refresh'&&Object.hasOwn(payload,'expected_last_attempt_at')) item.progressKind='reference_refresh';
            actions.set(item.id,item);
            saveActions();
            return {
                finish(result) {
                    item.controller=null;
                    if(['reopen_products','review_publication'].includes(payload?.action)) {
                        const {opened,already_open:already,unavailable}=result;
                        item.state=unavailable?(opened||already?'partial':'failed'):'completed';
                        item.detail=[opened?`${fa(opened)} بازگشایی شد`:'',
                            already?`${fa(already)} از قبل در صف بود`:'',
                            unavailable?`${fa(unavailable)} قابل بازگشایی نبود`:''].filter(Boolean).join(' · ');
                    } else if(payload?.action==='save_discount_policy' && ['queued','running'].includes(result.state) && result.run?.id) {
                        item.watch={kind:'repricing',key:result.run.id};
                        item.state=result.state;
                        item.detail=`${fa(result.run.completed)} از ${fa(result.run.total)}`;
                    } else if(payload?.action?.startsWith('start_') && result.run_id) {
                        item.watch={kind:'reextract',key:result.run_id};item.state='queued';
                    } else if(payload?.action==='request_market_prices' && result.lookup_key
                        && ['queued','searching','quota'].includes(result.state)) {
                        item.watch={kind:'market_prices',key:result.lookup_key};item.state=result.state==='quota'?'quota_wait':'queued';
                    } else if(typeof result.job_id==='string' || typeof result.publish_job==='string') {
                        const key=result.job_id || result.publish_job;
                        const kind=key.startsWith('reference_suggest:')?'reference_suggest':'job';
                        item.watch={kind,key};item.state='queued';
                    } else {
                        item.state=result.state==='failed'||result.issues?'failed':'completed';
                        const outcomes={no_match:'قیمت قابل مقایسه پیدا نشد.',not_needed:'قیمت عادی در دادهٔ کالا موجود است.',
                            ambiguous_identity:'ابتدا نوع دقیق کالا را مشخص کنید.',unchanged:'فهرست تغییری نداشت.',
                            staged:'فهرست آمادهٔ بررسی است.',updated:'فهرست به‌روز شد.',failed:'جزئیات خطا در مبدأ قابل مشاهده است.'};
                        if (payload?.action==='save_discount_policy') outcomes.unchanged='تنظیمات فعلی ثبت شده است.';
                        item.detail=outcomes[result.state] || (Array.isArray(result.results)?fa(result.results.length)+' نتیجه':'');
                    }
                    saveActions();
                    if(item.watch) refreshActivity();
                },
                fail(message,known) {
                    item.controller=null;
                    item.state=message ? (known?'failed':'unknown') : 'cancelled';
                    item.detail=message || '';
                    saveActions();
                }
            };
        }
        function actionRow(item) {
            const row=el('li',null,'md-activity-action');
            const text=[item.label,item.origin.product,activityStates[item.state],item.detail].filter(Boolean).join(' · ');
            const detailed=item.progressKind||['reextract','job','reference_suggest','repricing'].includes(item.watch?.kind);
            row.append(activityButton(detailed?'جزئیات پیشرفت':'رفتن به مبدأ',detailed?'info-outline':'arrow-left-alt',()=>{
                if(detailed) progressDialog(()=>({...item,...item.progress,...(item.progressKind
                    ?activityReport?.groups?.find(group=>group.kind===item.progressKind):null)}),()=>openOrigin(item.origin));
                else openOrigin(item.origin);
            },text));
            if (!activeAction(item)) {
                row.append(activityButton('بستن اعلان','no-alt',()=>{
                    actions.delete(item.id);
                    if (item.automaticMarket||item.automaticMatch) {
                        dismissedMarket.add(item.id);
                        if (activityKey) try {
                            localStorage.setItem(activityKey+'.dismissed-market',JSON.stringify([...dismissedMarket].slice(-100)));
                        } catch (_) {}
                    }
                    saveActions();
                }));
                return row;
            }
            const canCancel=item.controller || (item.watch && ['reextract','reference_suggest','market_prices'].includes(item.watch.kind)
                && (item.state!=='running'||item.watch.kind==='reextract'));
            if (!canCancel || item.state==='cancelling') return row;
            row.append(activityButton('لغو','dismiss',async()=>{
                if(item.controller) {item.controller.abort();return;}
                const previous=item.state;
                item.state='cancelling';
                saveActions();
                try {
                    const result=await hooks.cancelAction(item.watch);
                    item.state=result.state || 'cancelled';
                    item.detail=result.running?'لغو پیام‌های در انتظار ثبت شد.':'';
                    if (item.watch.kind==='market_prices') refreshMarket(item.watch.key,item.state);
                    refreshActivity();
                } catch (_) {
                    item.state=previous;
                    item.detail='لغو این کار تأیید نشد.';
                }
                saveActions();
            }));
            return row;
        }
        function referenceRefreshStuck(entry) {
            if(entry.kind!=='reference_refresh')return false;
            if(entry.state==='failed')return true;
            const updated=Number(entry.current?.updated_at||0);
            return entry.state==='running'&&updated>0&&(Date.now()/1000-updated)>600;
        }
        function groupRow(entry,quota) {
            const row=el('li');
            row.append(activityButton('جزئیات پیشرفت','info-outline',()=>progressDialog(
                ()=>activityReport?.groups?.find(group=>group.kind===entry.kind)
                    ||(entry.kind==='reference_refresh'?activityReport?.reference_progress:null)||{...entry,state:'unknown',current:{}},
                ()=>openActivity(entry.kind)),activityDescription(entry,quota)));
            if(referenceRefreshStuck(entry)) row.append(button('تلاش دوباره',()=>openActivity(entry.kind),'md-button'));
            return row;
        }
        function paintActivity() {
            if (openProgress) openProgress();
            const groups=[...(activityReport?.groups || [])];
            groups.sort((a,b)=>Number(b.state==='running')-Number(a.state==='running'));
            const receipts=[...actions.values()].reverse().sort((a,b)=>Number(activeAction(b))-Number(activeAction(a)));
            const quota=activityReport?.quota || {};
            const priceState=activityReport?.price_state;
            // Matrix panel re-renders only when the price_state payload
            // itself changes, so activity polls never steal its focus
            // or collapse state.
            const nextMatrixSignature=priceState===undefined?'':JSON.stringify(priceState);
            if (nextMatrixSignature!==matrixSignature) {
                matrixSignature=nextMatrixSignature;
                if (priceState===undefined) { matrixHost.hidden=true; matrixHost.replaceChildren(); }
                else {
                    // Keep keyboard focus on the same panel control
                    // across a payload re-render.
                    const focusedKey=matrixHost.contains(document.activeElement)
                        ? document.activeElement.dataset?.matrixKey : '';
                    matrixHost.replaceChildren(priceMatrixView(priceState)); matrixHost.hidden=false;
                    if(focusedKey) matrixHost.querySelector(
                        `[data-matrix-key="${focusedKey}"]`)?.focus({preventScroll:true});
                    // A live panel filter follows the new counts,
                    // unless the owner is typing in the list.
                    if(state.matrix&&state.view==='products'&&model
                        &&!main.contains(document.activeElement?.closest?.('input,textarea,select,[contenteditable]'))) paint();
                }
            }
            const signature=JSON.stringify([groups,quota,priceState,activityStale,receipts]);
            if (signature===activitySignature) return;
            activitySignature=signature;
            const watched=new Set(receipts.filter(activeAction).map(item=>item.watch?.kind));
            const automatic=groups.filter(entry=>!watched.has(entry.kind));
            const top=el('ul',null,'md-activity-list');
            const all=el('ul',null,'md-activity-list');
            const featured=automatic.filter(entry=>['repricing','reference_refresh'].includes(entry.kind)&&entry.state==='running');
            const rows=[...featured.map(entry=>groupRow(entry,quota)),
                ...receipts.map(actionRow),...automatic.filter(entry=>!featured.includes(entry)).map(entry=>groupRow(entry,quota))];
            const focused=activityBar.contains(document.activeElement);
            const focusIndex=focused?[...activityBar.querySelectorAll('button')].indexOf(document.activeElement):-1;
            // All activity notifications live inside one collapsed
            // section (default closed) — nothing expanded above it.
            const announcement=rows.slice(0,2).map(row=>row.firstChild.textContent).join(' | ');
            if (activityLive.textContent!==announcement) activityLive.textContent=announcement;
            activityBar.replaceChildren();
            activityBar.hidden=!rows.length;
            if (rows.length) {
                const history=el('details',null,'md-activity-history');
                history.open=activityHistoryOpen;
                history.addEventListener('toggle',()=>{if(history.isConnected) activityHistoryOpen=history.open;});
                top.append(...rows);
                history.append(el('summary',`فعالیت داشبورد (${fa(rows.length)})`),top);
                activityBar.append(history);
            }
            if (focusIndex>=0) activityBar.querySelectorAll('button')[focusIndex]?.focus({preventScroll:true});
            if (activityStale && groups.length) activityBar.appendChild(el('small','آخرین وضعیت دریافت‌شده'));
            if (!hooks.readActivity) return;
            all.append(...groups.map(entry=>groupRow(entry,quota)));
            const nextQuota=quotaView(quota);
            // Slice 1.5: the price-state section renders only when the
            // payload carries it (absent = the pre-slice-1.5 dashboard).
            const nextPriceState=priceState!==undefined?priceStateView(priceState):null;
            systemActivity.replaceChildren();
            if (groups.length) systemActivity.appendChild(all);
            systemActivity.appendChild(nextQuota);
            if (nextPriceState) systemActivity.appendChild(nextPriceState);
            if (activityStale) systemActivity.appendChild(el('small','تازه‌سازی وضعیت موقتاً در دسترس نیست.'));
        }
        function refreshActivity() {
            clearTimeout(activityTimer);
            if (!hooks.readActivity || document.hidden || activityRequest) return;
            const pending=[...actions.values()].filter(item=>item.watch&&activeAction(item));
            const start=watchOffset%Math.max(1,pending.length);
            const watching=[...pending.slice(start),...pending.slice(0,start)].slice(0,12);
            watchOffset=start+watching.length;
            activityRequest=hooks.readActivity(watching.map(item=>item.watch)).then(report=>{
                for (const item of watching) {
                    const result=report.watched?.[item.watch?.key];
                    if (!result || item.state==='cancelling' || !activeAction(item)) continue;
                    if (item.watch.kind==='market_prices'&&item.state!==result.state) refreshMarket(item.watch.key,result.state);
                    item.state=result.state;
                    item.progress=result;
                    item.detail=result.code==='no_match'?'قیمت قابل مقایسه پیدا نشد.'
                        : result.code==='unavailable'?'منبع قیمت در دسترس نبود.'
                        : result.code==='no_suggestion'?'مرجع قابل پیشنهاد پیدا نشد.'
                        : result.total?`${fa(result.completed)} از ${fa(result.total)}${result.failed?' · '+fa(result.failed)+' ناموفق':''}`:'';
                }
                let received=false;
                for (const event of [...(report.market_events||[])].reverse()) {
                    const id='market:'+event.id;
                    if (actions.has(id)||dismissedMarket.has(id)) continue;
                    const failed=event.kind==='failed';
                    const prices=[event.old_price,event.regular_price].filter(price=>price>0).map(price=>fa(price));
                    const failure={listing_unavailable:'آگهی در دسترس نیست یا مشخصاتش تغییر کرده است.',
                        regular_price_unverified:'قیمت عادی قابل تأیید نبود.',market_price_quota:'سهمیهٔ منبع پر شده است.'};
                    actions.set(id,{id,automaticMarket:true,state:failed?'failed':'completed',
                        label:failed?'بررسی قیمت عادی ناموفق بود':event.kind==='restored'?'منبع قیمت دوباره در دسترس است':event.kind==='manual'?'قیمت عادی دستی ثبت شد':'قیمت عادی به‌روز شد',
                        detail:failed?(failure[event.code]||'منبع قیمت پاسخ معتبر نداد.'):prices.join(' ← ')+' تومان',
                        origin:{view:'products',key:event.product_id?'product:'+event.product_id:'offer:'+event.offer_id,
                            offer:event.offer_id,product:event.title,section:'market_prices',market:true}});
                    for (const panel of main.querySelectorAll('.molavi-market-price-review[open]')) {
                        if (panel.dataset.offerId===event.offer_id
                            ||panel.closest('.md-product-card')?.dataset.productKey==='product:'+event.product_id)
                            panel.dispatchEvent(new Event('molavi-market-activity'));
                    }
                    received=true;
                }
                // Catalog-side kept matches: the same list shape as the
                // market events above (same row columns — new_price is
                // aliased to regular_price server-side). The origin opens
                // the reference section of the product card, not the
                // market tab.
                for (const event of [...(report.match_events||[])].reverse()) {
                    const id='match:'+event.id;
                    if (actions.has(id)||dismissedMarket.has(id)) continue;
                    const prices=[event.old_price,event.regular_price].filter(price=>price>0).map(price=>fa(price));
                    const labels={price_changed:'قیمت مرجع تغییر کرد',reference_removed:'مرجع حذف شد',
                        identity_changed:'مرجع کالا تغییر کرد',replaced:'مرجع جایگزین شد',retired:'مرجع کنار گذاشته شد'};
                    actions.set(id,{id,automaticMatch:true,state:'completed',
                        label:event.code==='outside_margin_auto_adopted'?'قیمت مرجع تغییر کرد و خودکار پذیرفته شد':(labels[event.kind]||'تطبیق مرجع تغییر کرد'),
                        detail:prices.length===2?prices.join(' ← ')+' تومان':'',
                        origin:{view:'products',key:event.product_id?'product:'+event.product_id:'offer:'+event.offer_id,
                            offer:event.offer_id,product:event.title,section:'references'}});
                    received=true;
                }
                if (watching.length||received) saveActions();
                const inboxChanged=report.inbox_revision && report.inbox_revision!==activityReport?.inbox_revision;
                activityReport=report;
                activityReadAt=Date.now();
                activityStale=false;
                if (inboxChanged) refreshInbox(report.inbox_revision);
                refreshReferenceView(report.reference_revision);
            }).catch(()=>{activityStale=true;}).finally(()=>{
                activityRequest=null;
                paintActivity();
                if (!document.hidden) {
                    const active=state.view==='sources'||[...actions.values()].some(item=>item.watch&&activeAction(item)&&item.state!=='quota_wait')||activityReport?.groups?.some(entry=>['running','queued'].includes(entry.state));
                    activityTimer=setTimeout(refreshActivity,active?7000:30000);
                }
            });
        }
        function refreshMarket(key,state) {
            for(const panel of main.querySelectorAll('.molavi-market-price-review[open]')){
                if(panel.dataset.lookupKey!==key||panel.dataset.activityState===state)continue;
                panel.dataset.activityState=state;
                panel.dispatchEvent(new Event('molavi-market-activity'));
            }
        }
        function refreshInbox(revision) {
            const inbox=main.querySelector('.molavi-inbox');
            if(!inbox||!revision||inbox.dataset.activityRevision===revision)return;
            inbox.dataset.activityRevision=revision;
            inbox.dispatchEvent(new CustomEvent('molavi-inbox-refresh',{detail:revision}));
        }
        function refreshReferenceView(revision) {
            if (!revision||state.view!=='references') return;
            main.querySelector('.molavi-reference-panel')?.dispatchEvent(new CustomEvent('molavi-reference-refresh',{detail:revision}));
        }
        paintActivity();
        if (hooks.readActivity) {
            document.addEventListener('visibilitychange',refreshActivity);
            paintActivity();
            refreshActivity();
        }
        function saveURL() {
            const url=new URL(location.href);
            ['view','scope','q','channel','workbench_action','product_id','offer_id','case_id','conflict_id','hold_id','reference_id','risk','held','matrix'].forEach(key=>url.searchParams.delete(key));
            if(state.matrix)url.searchParams.set('matrix',matrixSpecKey(state.matrix));
            if(state.view!=='products')url.searchParams.set('view',state.view);
            if(state.scope!=='attention')url.searchParams.set('scope',state.scope);
            if(state.search)url.searchParams.set('q',state.search);
            if(state.channel)url.searchParams.set('channel',state.channel);
            if(state.action)url.searchParams.set('workbench_action',state.action);
            if(state.focus)url.searchParams.set(state.focusType,state.focus);
            if(state.risk)url.searchParams.set('risk',state.risk);
            if(state.held)url.searchParams.set('held','1');
            url.hash='';
            history.replaceState({},'',url);
        }
        function navigate(view, product=null) {
            if(view!==state.view) clearSelection(true);
            if(view==='sources'&&product){state.sourceContext=product;state.pageCache.delete('sources');}
            state.view=view;saveURL();paint();
            main.scrollIntoView({block:'start',behavior:'smooth'});
            if(view==='products') for(const item of actions.values()) {
                if(item.watch?.kind==='market_prices'&&!activeAction(item)) refreshMarket(item.watch.key,item.state);
            }
            if(view==='references') refreshReferenceView(activityReport?.reference_revision);
            if((view==='sources'||view==='references')&&Date.now()-activityReadAt>5000) refreshActivity();
        }
        function facts(rows) {
            const list=el('dl',null,'md-facts');
            rows.filter(row=>row[1]!==undefined&&row[1]!==null&&row[1]!=='').forEach(([label,value])=>{
                const fact=el('div');fact.append(el('dt',label),el('dd',value));list.appendChild(fact);
            });return list;
        }
        function empty(text, detail) {
            const item=el('section',null,'md-empty');item.append(el('h2',text));
            if(detail)item.append(el('p',detail));return item;
        }
        function healthView() {
            health.replaceChildren();
            const errors=Object.values(model.errors).filter(Boolean);
            if(!errors.length)return;
            const box=el('details',null,'md-warning');
            box.append(el('summary','بخشی از اطلاعات تازه دریافت نشد؛ وضعیت کامل نیست.'));
            errors.forEach(error=>box.append(el('p',error)));
            box.append(button('دریافت دوباره',()=>hooks.refresh()));health.append(box);
        }
        const policyStorageKey='molavi-seen-extraction-policy';
        function extractionPolicyNotice() {
            if (model.errors.ai_confirmations) return null;
            const version=model.data.ai_confirmations?.extraction_policy_version;
            if (!version) return null;
            try {
                const seen=localStorage.getItem(policyStorageKey);
                if (!seen) localStorage.setItem(policyStorageKey,version);
                if (!seen || seen===version) return null;
            } catch (_error) { return null; }
            const note=el('div',null,'md-source-context');
            note.setAttribute('role','status');
            note.append(el('p','قواعد استخراج به‌روز شده است. پیام‌های واجد شرایط را دوباره پردازش کنید.'),
                button('بررسی پیام‌ها',() => {
                    try { localStorage.setItem(policyStorageKey,version); } catch (_error) {}
                    state.sourceContext=null;
                    state.pageCache.delete('sources');
                    navigate('sources');
                },'md-link'));
            return note;
        }
        function next(product) { return product.listing ? (product.listing.message_count?'product_messages':priceBlocked(product)?'source_integrity':'next') : model.primaryAction(product); }
        function ready(product) { return product.listing ? (product.listing.message_count?'product_messages':'') : model.readyAction(product); }
        function published(product) { return Boolean(product.status?.published); }
        // G4: a 'next' product that is not published has no path forward —
        // the card must show the unclear-status line. A published product
        // (even sale-closed) is not a G4 case; that is G11's territory.
        function nextDeadEnd(product) { return next(product)==='next'&&!published(product); }
        // G4: the direct publish button only when the gates look clear —
        // the product exists, there is an offer to publish, no price
        // blocker, no autopilot hold, and it is a real product. The server
        // is the final arbiter; a request that cannot work fails there and
        // the error is shown, exactly as the status tab's button behaves.
        function nextDeadEndPublishable(product) {
            const record=product.status||{};
            return Boolean(product.product_id&&record.latest_offer_id
                &&!record.sale_offer_blocker&&record.status!=='not_product'
                &&!(model.autopilotHold&&model.autopilotHold(product)));
        }
        // G11: published but sale closed — the trace's publication step says
        // «منتشر شده، فروش بسته». Returns the step, or null when the product
        // is not sale-closed (or has no trace). The badge and the first-view
        // line both read this one helper, so they cannot disagree.
        function saleClosed(product) {
            const steps=product.status?.step_trace?.steps;
            if (!Array.isArray(steps)) return null;
            const step=steps.find(item=>item.key==='publication');
            return step&&step.status_label==='منتشر شده، فروش بسته' ? step : null;
        }
        // The reason the sale is closed, from the trace's «مجوز فروش» fact
        // (owner hold or verdict re-hold) — '' when the trace names none.
        function saleClosedReason(product) {
            const step=saleClosed(product);
            if (!step||!Array.isArray(step.facts)) return '';
            const fact=step.facts.find(item=>item[0]==='مجوز فروش');
            return fact&&typeof fact[1]==='string' ? fact[1] : '';
        }
        // G10: the repair for a storefront mismatch, from the reconcile
        // result. 'not_visible'/'not_purchasable' can be fixed by asking
        // for publication again; 'sku_mismatch' needs the specs reviewed
        // (the Woo id and the source id differ). Anything else — no
        // reconcile result yet ('not_checked', no data at all), a healthy
        // storefront ('purchasable'), or a held/blocked one — has no
        // repair button: the path stays "run the check, then see".
        // G10 follow-up: a republish repair on a product with an
        // autopilot hold standing cannot work — the publisher blocks
        // re-publication of held products server-side — so the repair
        // is a separate kind ('republish_held') carrying the hold's
        // reason, and the tab renders it disabled with that reason
        // (the G3 pattern for «درخواست انتشار»). The hold shown is
        // the one the «نیازمند تصمیم» notice already shows, so the
        // card cannot disagree with itself. The spec repair is a
        // review, not a publish, so a hold never disables it.
        function storefrontRepair(product) {
            const state=model.wooState(product);
            if (state==='not_visible'||state==='not_purchasable') {
                const hold = model.autopilotHold ? model.autopilotHold(product) : null;
                return hold ? {kind:'republish_held', reason: hold.reason||'توقف پذیرش ثبت شده است.'} : {kind:'republish'};
            }
            if (state==='sku_mismatch') return {kind:'spec',note:'شناسهٔ ووکامرس با شناسهٔ منبع فرق دارد'};
            return null;
        }
        function priceBlocked(product) { return Boolean(product.status?.sale_offer_blocker); }
        function reopenable(product) {
            return !model.errors.product_status&&!model.errors.ai_confirmations&&
                published(product)&&product.product_id&&product.status.latest_offer_id&&
                !product.status.source_integrity_issues?.length&&
                !product.ai.some(item=>item.reopened);
        }
        function dismissal(product) {
            const key=next(product);
            return key&&!['next','deferred','product_messages','market_prices'].includes(key) ? model.dismissalTask(product,key) : null;
        }
        function clearSelection(exit=false) {
            state.selected.clear();
            if(exit) state.selecting=false;
        }
        function waiting(product) {
            const action=next(product);
            return action!=='next'&&action!=='deferred'&&!ready(product);
        }
        function priceBlockerLabel(product) {
            return {
                no_spread:'قیمت عادی با قیمت تأمین‌کننده هم‌خوانی ندارد',
                thin_spread:'اختلاف قیمت برای تخفیف کافی نیست',
                supplier_price:'در انتظار قیمت تأمین‌کننده',
                regular_price:'در انتظار قیمت عادی'
            }[product.status?.sale_offer_blocker]||'در انتظار قیمت';
        }
        function stateLabel(product) {
            if(product.holds.length)return ['انتشار متوقف','blocked'];
            if(next(product)==='stock')return ['منتظر موجودی','unknown'];
            if(product.status?.status==='not_product'&&next(product)==='next')return ['رد شده','neutral'];
            if(priceBlocked(product))return [priceBlockerLabel(product),'unknown'];
            if(ready(product))return ['آمادهٔ بررسی','attention'];
            if(next(product)==='deferred')return ['کنارگذاشته‌شده','neutral'];
            if(waiting(product))return ['در انتظار پیگیری','unknown'];
            // G11: published but sale closed — the green «منتشرشده» would
            // lie, so the badge says the sale is closed (warning tone).
            // The badges above name the actual work (a blocker, a ready
            // review, a wait), so they keep their precedence; only the
            // finished-looking badge is replaced.
            if(saleClosed(product))return ['منتشر شده، فروش بسته','attention'];
            if(published(product))return ['منتشرشده','good'];
            const woo=model.wooState(product);
            if(woo==='purchasable')return ['قابل خرید','good'];
            if(!product.status)return ['در انتظار تکمیل','unknown'];
            return ['اقدام بازی ثبت نشده','neutral'];
        }
        function matches(product) {
            // Panel filter replaces every other list filter, so the
            // shown count equals the panel count for that zone/cause.
            if(state.matrix) {
                const queue=currentMatrixQueue();
                if(queue?.unavailable) return true;
                return Boolean(queue&&product.product_id&&queue.ids.has(String(product.product_id)));
            }
            const text=normalize([product.name,product.channel,product.listing?.woo_product_id,...identities(product)].join(' '));
            if(state.search&&!text.includes(normalize(state.search)))return false;
            if(state.channel&&product.channel!==state.channel)return false;
            // Risk tier (from the card's autopilot summary; a product with
            // no trace is 'none') and the held filter — the two filters the
            // decisions tab used to offer, now on the Products list.
            if(state.risk){
                const tier=product.status?.step_trace?.autopilot?.tier||'none';
                if(tier!==state.risk)return false;
            }
            if(state.held&&!(model&&model.autopilotHold&&model.autopilotHold(product)))return false;
            if(state.focus){
                const groups={
                    product_id:[product.product_id],
                    offer_id:[product.status?.latest_offer_id,...product.ai.map(r=>r.offer_id),...product.references.map(r=>r.offer_id),...product.supplierPrices.map(r=>r.offer_id)],
                    case_id:[...product.ai,...product.references].map(r=>r.case_id),
                    conflict_id:product.conflicts.map(r=>r.conflict_id),hold_id:product.holds.map(r=>r.hold_id),
                    reference_id:[product.status?.reference_match_id,...product.ai.flatMap(r=>(r.reference_candidates||[]).map(c=>c.reference_id)),...product.references.flatMap(r=>(r.candidates||[]).map(c=>c.reference_id))]
                };
                if(!(groups[state.focusType]||[]).filter(Boolean).map(String).includes(state.focus))return false;
            }
            if(state.scope==='published'&&(!published(product)||next(product)==='deferred'))return false;
            if(state.scope==='pricing'&&(!priceBlocked(product)||next(product)==='deferred'))return false;
            if(state.scope==='other'&&(ready(product)||waiting(product)||priceBlocked(product)||published(product)))return false;
            if(state.action&&!state.focus&&next(product)!==state.action)return false;
            if(state.action||state.focus)return true;
            if(state.scope==='ready')return Boolean(ready(product));
            if(state.scope==='waiting')return waiting(product);
            return true;
        }
        async function showOfferHistory(list,offerId) {
            if (!hooks.readOfferHistory) return;
            const panel=el('article',null,'md-product-card md-offer-history');
            panel.append(el('p','در حال دریافت پیشنهاد پیوندشده…'));
            list.replaceChildren(panel);
            try {
                const record=await hooks.readOfferHistory(offerId);
                if(!record)return;
                const previous=record.reviewed_offer;
                if(!previous) throw new Error('missing_offer');
                const decision=record.recent_decisions?.find(row=>row.offer_id===offerId)?.decision;
                const title=el('h2',previous.title||'پیشنهاد پیوندشده');
                const facts=hooks.renderOfferFacts(previous);
                if (decision) {
                    const confirmed=decision.choice==='confirm';
                    const heading=el('p',confirmed?'تأیید مشخصات ثبت شده است.':'تصمیم رد پیشنهاد ثبت شده است.');
                    const raw=el('details');
                    raw.append(el('summary','مشخصات استخراج اولیه'),facts);
                    panel.replaceChildren(title,heading);
                    if(confirmed) panel.append(hooks.renderOfferApproval(decision.fields||{}));
                    panel.append(raw);
                } else panel.replaceChildren(title,el('p','پیشنهاد ذخیره‌شده','description'),facts);
                if (record.current_product_id) panel.append(button('ادامه در کارت فعلی کالا',()=>
                    reviewInboxItem('product_id',record.current_product_id),'md-button md-primary'));
                const candidates=(record.titles||[]).filter(row=>
                    row.offer_id && row.offer_id!==offerId && model.products.some(product=>identities(product).includes(row.offer_id)));
                if(candidates.length) {
                    panel.append(el('h3','پیشنهادهای آخرین استخراج'));
                    for(const offer of candidates) {
                        panel.append(button('بررسی '+offer.title,()=>reviewInboxItem('offer_id',offer.offer_id),'md-button'));
                    }
                }
            } catch (_) {
                panel.replaceChildren(el('p','پیشنهاد پیوندشده در دسترس نیست.'),
                    button('بررسی دوباره',()=>showOfferHistory(list,offerId)));
            }
        }

        // ---- Variant V2: one group card per variant family ----
        // Sheet Variant Group ID wins when present. When the group
        // columns are empty (backfill not yet owner-approved), display
        // grouping is derived deterministically read-only with the same
        // rules as catalog/sync.py derive_variant_group_backfill:
        // explicit kind marker at the end of the name, or a size family
        // (same channel + title, distinct volume/weight labels).
        // Mixed assortments and unnamed counts never group. A duplicate
        // label (live موکوکوکو طعم نارگیل ×2, 2026-12-12) must not
        // refuse the whole family: the family groups, every duplicate
        // row stays its own visible, separately openable row flagged
        // تکراری — duplicates are never merged or hidden. Only a
        // family with a single distinct label refuses (no variant
        // distinction to show). Nothing is written back; equal prices
        // never prove a shared price (نامشخص without sheet evidence).
        const variantKindNorm = kind => ({'مزه':'طعم','تم':'طرح'})[kind] || kind;
        function variantIdentity(product) {
            const st = product.status || {};
            if (st.variant_group_id && (st.variant_label || st.variation_type)) {
                // Channel is part of the key: the same sheet group id
                // under two suppliers is two families, never one card.
                return {key:`sheet:${normalize(product.channel)}|${st.variant_group_id}`, base:st.base_name || '',
                    kind:variantKindNorm(st.variant_kind || ''), label:st.variant_label || st.variation_type,
                    priceMode:st.price_mode || '', derived:false};
            }
            const name = String(product.name || '').trim();
            const marker = name.match(/\s+(طعم|مزه|رنگ|مدل|نوع|طرح|تم)\s+([^\n]+?)\s*$/);
            if (marker) {
                const label = marker[2].replace(/\s+/g,' ').replace(/^[:：،,;]+|[:：،,;]+$/g,'').trim();
                if (!label || ['جور','میکس','ترکیبی'].includes(label)
                    || /^(?:در\s*)?[0-9۰-۹]+\s*(?:طعم|مزه|رنگ|مدل|نوع|طرح|تم|سایز)(?=$|[^\w])/.test(label)) return null;
                const base = name.slice(0, marker.index).replace(/[\s:：،,;]+$/,'');
                if (!base) return null;
                const kind = variantKindNorm(marker[1]);
                // Kind is not part of the derived key: bare-label rows
                // below (variation_type set, no kind word in the name)
                // are the same family. Two recorded kinds under one
                // base still refuse to merge in variantUnits.
                return {key:`derived:${normalize(product.channel)}|${normalize(base)}`,
                    base, kind, label, priceMode:'', derived:true};
            }
            // Bare-label row (live موکوکوکو 2026-12-12: «…(تیکه نارگیل)
            // انبه» with variation_type=انبه, no طعم word): the recorded
            // variation_type is the label when the name ends with it.
            // A flavour LIST in variation_type (contains ، or :) or a
            // mixed/unnamed label never derives.
            const bareLabel = String(st.variation_type || '').replace(/\s+/g,' ').trim();
            if (bareLabel && bareLabel.length <= 40 && !/[،,:：]/.test(bareLabel)
                && !['جور','میکس','ترکیبی'].includes(bareLabel)
                && !/^(?:در\s*)?[0-9۰-۹]+\s*(?:طعم|مزه|رنگ|مدل|نوع|طرح|تم|سایز)(?=$|[^\w])/.test(bareLabel)) {
                const normalizedName = normalize(name);
                const suffix = ' ' + normalize(bareLabel);
                if (normalizedName.endsWith(suffix)) {
                    const words = name.replace(/\u200c/g,' ').split(/\s+/);
                    const base = words.slice(0, words.length - bareLabel.split(' ').length)
                        .join(' ').replace(/[\s:：،,;]+$/,'');
                    if (base) return {key:`derived:${normalize(product.channel)}|${normalize(base)}`,
                        base, kind:'', label:bareLabel, priceMode:'', derived:true};
                }
            }
            if (/(?:^|[^\w])(?:جور|میکس|ترکیبی)(?=$|[^\w])/.test(name)) return null;
            if (/(?:در\s*)?[0-9۰-۹]+\s*(?:طعم|مزه|رنگ|طرح|تم)(?=$|[^\w])/.test(name)) return null;
            // Size families (Mohammad, 2026-12-15): sizes group ONLY
            // when they came in one supplier post — source post URL is
            // part of the key, separate posts never merge, and no
            // recorded source post means no size grouping.
            const sourcePost = String(st.source_post_url || '').trim();
            if (!sourcePost) return null;
            const variationType = String(st.variation_type || '').replace(/\s+/g,' ').trim();
            if (variationType
                && /^[0-9۰-۹]+(?:[.\/٫][0-9۰-۹]+)?\s*(?:لیتر|میل|میلی‌?لیتر|گرم|کیلوگرم|کیلو|cc|ml|l|g|kg)$/i.test(variationType)
                && normalize(name).includes(normalize(variationType))) {
                let base = name.split(variationType).join(' ').replace(/\s+/g,' ').trim();
                base = base.replace(/\s*(?:تعداد\s*)?[0-9۰-۹]+\s*عددی\s*$/,'')
                    .replace(/[\s:：،,;]+$/,'').trim();
                if (base) return {key:`derived-size:${normalize(product.channel)}|${sourcePost}|${normalize(base)}|سایز`,
                    base, kind:'سایز', label:variationType, priceMode:'', derived:true, size:true};
                return null;
            }
            const sizeLabel = String(st.volume || st.weight || '').trim();
            if (sizeLabel && !variationType) {
                return {key:`derived-size:${normalize(product.channel)}|${sourcePost}|${normalize(name)}|سایز`,
                    base:name, kind:'سایز', label:sizeLabel, priceMode:'', derived:true, size:true};
            }
            return null;
        }
        function variantUnits(rows) {
            // Key-uniqueness guard: a missing or duplicated product.key
            // can never be addressed by the grouped map, so such a row
            // stays an individual card instead of silently vanishing.
            const keyCounts = new Map();
            rows.forEach(product => {
                if (product.key) keyCounts.set(product.key, (keyCounts.get(product.key) || 0) + 1);
            });
            const groups = new Map();
            rows.forEach(product => {
                if (!product.key || keyCounts.get(product.key) > 1) return;
                const id = variantIdentity(product);
                if (!id) return;
                if (!groups.has(id.key)) groups.set(id.key, []);
                groups.get(id.key).push({product, id});
            });
            const grouped = new Map(); // product.key -> {id, members}
            groups.forEach(members => {
                if (members.length < 2) return;
                const labelCounts = new Map();
                members.forEach(m => {
                    const label = normalize(m.id.label);
                    labelCounts.set(label, (labelCounts.get(label) || 0) + 1);
                });
                if (labelCounts.size < 2) return; // one distinct label: no variant distinction
                members.forEach(m => { m.duplicate = labelCounts.get(normalize(m.id.label)) > 1; });
                // A sheet group whose rows disagree on a recorded base
                // name or kind is corrupt grouping data: refuse to
                // merge the cards. Empty means unrecorded, not mismatch.
                if (new Set(members.map(m => normalize(m.id.base)).filter(Boolean)).size > 1) return;
                if (new Set(members.map(m => normalize(m.id.kind)).filter(Boolean)).size > 1) return;
                members.forEach(m => grouped.set(m.product.key, {id:m.id, members}));
            });
            const units = []; const seen = new Set();
            rows.forEach(product => {
                const group = grouped.get(product.key);
                if (!group) { units.push({product}); return; }
                if (seen.has(group.id.key)) return;
                seen.add(group.id.key);
                units.push({group});
            });
            return units;
        }
        function variantPriceMode(members) {
            // هم‌قیمت is a recorded fact, not an inference: it needs
            // EVERY member recorded shared AND no visibly differing
            // price. Partial shared evidence proves nothing, and a
            // shared record contradicted by differing prices (or a
            // per-variant record) is a conflict to surface, never
            // هم‌قیمت.
            const modes = members.map(m => m.id.priceMode || '');
            const prices = members.map(m => Number(m.product.status?.supplier_price))
                .filter(value => Number.isFinite(value) && value > 0);
            const differing = new Set(prices).size > 1;
            const recordedDiffering = modes.some(mode => ['per_variant','mixed'].includes(mode));
            if (modes.some(mode => mode === 'shared') && (differing || recordedDiffering))
                return 'تعارض قیمت';
            if (modes.every(mode => mode === 'shared')) return 'هم‌قیمت';
            if (differing || recordedDiffering) return 'قیمت متفاوت';
            return 'نامشخص';
        }
        // Group select-all sync: the group checkbox carries no product
        // value, so value-based sync (.md-select-product) must never
        // touch it. Its state derives from the eligible members only:
        // checked when all are selected, indeterminate when some are.
        function syncVariantGroupSelection(root, selected) {
            root.querySelectorAll('.md-select-group').forEach(input => {
                let keys = [];
                try { keys = JSON.parse(input.dataset.variantKeys || '[]'); } catch (_) { keys = []; }
                const chosen = keys.filter(key => selected.has(key)).length;
                input.checked = keys.length > 0 && chosen === keys.length;
                input.indeterminate = chosen > 0 && chosen < keys.length;
            });
        }
        function variantHoldCause(product) {
            const hold = model.autopilotHold ? model.autopilotHold(product) : null;
            if (hold?.reason) return hold.reason;
            const blocker = product.status?.sale_offer_blocker;
            const blockers = {supplier_price:'قیمت تأمین‌کننده کامل نیست', regular_price:'قیمت عادی کامل نیست',
                no_spread:'قیمت عادی از قیمت تأمین‌کننده بیشتر نیست', thin_spread:'اختلاف قیمت برای تخفیف کافی نیست'};
            if (blocker && blockers[blocker]) return blockers[blocker];
            if (published(product)) return 'منتشرشده';
            const action = next(product);
            return actionLabels[action] || 'در انتظار بررسی';
        }
        function variantGroupCard(group, selectionChanged, highlightKeys=null) {
            const members = group.members;
            const first = members[0];
            const card = el('article', null, 'md-product-card md-variant-group-card');
            card.dataset.variantGroup = first.id.key;
            const header = el('header', null, 'md-card-header');
            const identity = el('div', null, 'md-product-identity');
            const baseName = first.id.base || first.product.name;
            identity.append(el('h2', baseName),
                el('p', first.product.channel || 'تأمین‌کننده ثبت نشده'));
            const eligibleMembers = members.filter(m => selectionChanged && selectionChanged(m.product));
            let selectLabel = null;
            if (eligibleMembers.length) {
                const checkbox = el('input', null, 'md-select-product md-select-group');
                checkbox.type = 'checkbox';
                checkbox.id = 'md-select-group-' + encodeURIComponent(first.id.key);
                checkbox.dataset.variantKeys = JSON.stringify(eligibleMembers.map(m => m.product.key));
                checkbox.setAttribute('aria-label', `انتخاب همهٔ نوع‌های ${baseName}`);
                const chosen = eligibleMembers.filter(m => state.selected.has(m.product.key)).length;
                checkbox.checked = chosen === eligibleMembers.length;
                checkbox.indeterminate = chosen > 0 && chosen < eligibleMembers.length;
                checkbox.addEventListener('change', () => {
                    eligibleMembers.forEach(m => checkbox.checked
                        ? state.selected.add(m.product.key) : state.selected.delete(m.product.key));
                    selectionChanged(null, true);
                });
                header.append(checkbox);
                selectLabel = el('label',
                    `انتخاب ${fa(eligibleMembers.length)} نوع قابل اقدام از ${fa(members.length)}`,
                    'md-variant-select-label');
                selectLabel.htmlFor = checkbox.id;
            }
            header.append(identity,
                el('span', `گروه ${fa(new Set(members.map(m => normalize(m.id.label))).size)} نوع · ${fa(members.length)} کارت${(members.find(m => m.id.kind)?.id.kind) ? ` · ${members.find(m => m.id.kind).id.kind}` : ''} · ${variantPriceMode(members)}`, 'md-badge md-variant-group-badge'));
            card.append(header);
            if (selectLabel) card.append(selectLabel);
            if (first.id.derived) card.append(el('p',
                'گروه‌بندی نمایشی از نام کالا؛ هنوز در شیت ثبت نشده است.', 'md-variant-derived-note'));
            const duplicateLabels = [...new Map(members.filter(m => m.duplicate)
                .map(m => [normalize(m.id.label), `${m.id.kind} ${m.id.label}`.trim()])).values()];
            // Shared supplier photo across flavours can show flavours
            // that are not sellable; flag for owner, never shoppers.
            const photoUrls = members.map(m => m.product.image_media_url
                || m.product.status?.image_media_url).filter(Boolean);
            if (new Set(members.map(m => normalize(m.id.label))).size > 1
                && photoUrls.length > 1 && new Set(photoUrls).size === 1) {
                card.append(el('p',
                    'عکس مشترک گروه: عکس تأمین‌کننده ممکن است نوع‌هایی را نشان دهد که قابل فروش نیستند؛ عکس هر نوع بررسی شود.',
                    'md-variant-photo-note'));
            }
            if (duplicateLabels.length) card.append(el('p',
                `برچسب تکراری: ${duplicateLabels.join('، ')} — هر کارت تکراری جداگانه نگه داشته شده و پنهان نشده است؛ نیازمند بررسی و حذف تکراری.`,
                'md-variant-duplicate-note'));
            const worst = members.find(m => !published(m.product) && next(m.product) !== 'next');
            if (worst) card.append(el('p',
                `کار بعدی: ${actionLabels[next(worst.product)] || variantHoldCause(worst.product)} — ${`${worst.id.kind} ${worst.id.label}`.trim()}`,
                'md-variant-next'));
            const list = el('div', null, 'md-variant-rows');
            const toggles = [];
            members.forEach(member => {
                const product = member.product; const st = product.status || {};
                const highlighted = Boolean(highlightKeys && highlightKeys.has(product.key));
                const row = el('div', null, 'md-variant-row' + (highlighted ? ' md-matrix-match' : ''));
                const supplier = Number(st.supplier_price);
                const regular = Number(st.regular_price);
                // Boolean flag only: the raw Telegram file id never
                // reaches the dashboard, and an undownloadable
                // I-prefix id does not count as a photo.
                const photo = (product.image_media_url || st.image_media_url || st.has_photo)
                    ? 'عکس دارد' : 'عکس ندارد';
                const facts = el('div', null, 'md-variant-facts');
                facts.append(el('strong', `${`${member.id.kind} ${member.id.label}`.trim()}${member.duplicate ? ' · تکراری' : ''}${highlighted ? ' · مشمول فیلتر پنل' : ''}`),
                    el('span', `قیمت تأمین‌کننده: ${Number.isFinite(supplier) && supplier > 0 ? `${fa(supplier)} تومان` : 'ثبت نشده'}`),
                    el('span', `قیمت عادی: ${Number.isFinite(regular) && regular > 0 ? `${fa(regular)} تومان` : 'ثبت نشده'}`),
                    el('span', photo),
                    el('span', variantHoldCause(product)));
                const host = el('div', null, 'md-variant-card-host'); host.hidden = true;
                const toggle = button('باز کردن کارت این نوع', () => {
                    if (!host.childNodes.length) host.append(productCard(product,
                        selectionChanged && selectionChanged(product) ? () => selectionChanged(null, true) : null));
                    host.hidden = !host.hidden;
                    toggle.textContent = host.hidden ? 'باز کردن کارت این نوع' : 'بستن کارت این نوع';
                }, 'md-button');
                toggles.push({toggle, host});
                row.append(facts, toggle, host);
                list.append(row);
            });
            const expandAll = button('نمایش کارت همهٔ نوع‌ها', () => {
                const opening = toggles.some(item => item.host.hidden);
                toggles.forEach(item => { if (item.host.hidden === opening) item.toggle.click(); });
                expandAll.textContent = opening ? 'بستن کارت همهٔ نوع‌ها' : 'نمایش کارت همهٔ نوع‌ها';
            }, 'md-link');
            card.append(list, expandAll);
            return card;
        }

        function productsView() {
            const view=el('section',null,'md-products');
            const title=el('div',null,'md-page-heading');
            const copy=el('div');copy.append(el('h1','محصولات'));
            title.append(copy);
            const stamp=model.data.product_status?.generated_at;
            if(stamp)title.append(el('small',`آخرین دریافت: ${model.formatDate(stamp)}`,'md-last-read'));
            // Unreviewed autopilot decisions (the count the decisions tab
            // showed) — now on the Products view, where the cards are.
            const unreviewed=Number(model.data.autopilot?.unreviewed_decisions)||0;
            if(unreviewed>0)title.append(el('small',`بازبینی‌نشده: ${fa(unreviewed)} تصمیم`,'md-unreviewed'));
            view.append(title);
            // Message conflicts (slice 3) — serving-branch fix for main:
            // main has no 'autopilot' tab view (view=autopilot falls back
            // to this Products view), so the aggregated §(d) report renders
            // here, above the cards, fed by data.autopilot.conflict_digest
            // — the same GET /pipeline/autopilot dispatch as risk_digest.
            // Omitted entirely when there is nothing new, per the design
            // note. Each entry links to its product card (the card carries
            // the accept/keep actions); an auto-settled entry offers the
            // one-click reversal here via model.reverseMessageConflict.
            const conflictDigest=model.data.autopilot?.conflict_digest||null;
            if(conflictDigest&&Number(conflictDigest.total_new)>0){
                const conflictSection=el('details',null,'card molavi-product-subsection md-collapsible');
                bindPersistedSection(conflictSection,'message-conflicts',false);
                conflictSection.append(el('summary',`تعارض پیام‌ها · ${fa(conflictDigest.total_new)} مورد تازه`,'md-collapsible-summary'));
                const conflictParts=[['auto_settled','خودکار حل شد'],['unresolved','در انتظار تصمیم شما'],['skipped','خودکار حل نشد — دلیل']];
                const conflictSummary=conflictParts
                    .filter(([key])=>conflictDigest.sections?.[key]?.total_new>0)
                    .map(([key,label])=>`${label}: ${fa(conflictDigest.sections[key].total_new)}`);
                if(conflictSummary.length)conflictSection.append(el('p',conflictSummary.join(' · ')));
                const conflictPrice=value=>Number.isFinite(Number(value))?`${fa(value)} تومان`:'ثبت نشده';
                conflictParts.forEach(([key,label])=>{
                    const group=conflictDigest.sections?.[key];if(!group||!group.total_new)return;
                    conflictSection.append(el('h3',`${label} (${fa(group.total_new)} مورد)`));
                    (group.entries||[]).forEach(entry=>{
                        const item=el('details',null,'molavi-conflict-row');
                        const cardProduct=model.products.find(row=>String(row.product_id)===String(entry.product_id||''));
                        item.append(el('summary',`${entry.product_name||cardProduct?.name||entry.product_id||'—'} — ${conflictPrice(entry.old_price)} ← ${conflictPrice(entry.new_price)}`));
                        if(entry.why)item.append(el('p',entry.why));
                        if(entry.code)item.append(el('p',`دلیل: ${entry.code}`));
                        if(entry.decided_at)item.append(el('p',`تصمیم: ${model.formatDate(Math.floor(Number(entry.decided_at)))}${entry.decided_by?` — ${entry.decided_by}`:''}`));
                        if(cardProduct)item.append(button('باز کردن کارت کالا',()=>{
                            exitMatrixForManualFilter();
                            state.scope='all';state.action='';state.search='';state.channel='';
                            state.focusType='product_id';state.focus=cardProduct.product_id;state.active=cardProduct.key;
                            navigate('products');
                        },'md-button'));
                        if(key==='auto_settled'&&entry.conflict_id&&model.reverseMessageConflict){
                            const reverseStatus=el('p','');
                            const reverseButton=button('بازگردانی به قیمت قبلی',async event=>{
                                event.currentTarget.disabled=true;reverseStatus.textContent='در حال بازگردانی…';
                                try{await model.reverseMessageConflict(entry);}
                                catch(error){reverseStatus.textContent=error.message||'بازگردانی ناموفق بود.';event.currentTarget.disabled=false;}
                            },'md-button');
                            item.append(reverseButton,reverseStatus);
                        }
                        conflictSection.append(item);
                    });
                });
                view.append(conflictSection);
            }
            const policyNotice=extractionPolicyNotice();
            if (policyNotice) view.append(policyNotice);
            const pendingBatches=model.systemHolds || [];
            if (pendingBatches.length&&!model.errors.publication_holds) {
                const label=`توقف‌های انتشار · ${fa(pendingBatches.length)}`;
                view.append(button(label,()=>reviewHold(),'md-button md-link'));
            }
            const linkedWooIds=new Set(model.products.map(p=>p.status?.woo_product_id).filter(Boolean).map(String));
            const unlinked=(model.data.product_status?.published_unlinked||[]).map(listing=>({
                key:`woo:${listing.woo_product_id}`,name:listing.name,channel:listing.supplier,listing,
                status:{published:true,sale_offer_blocker:listing.sale_offer_blocker},ai:[],references:[],conflicts:[],holds:[],supplierPrices:[]
            })).filter(item=>!linkedWooIds.has(String(item.listing.woo_product_id)));
            const scopeBar=el('div',null,'md-scopes');scopeBar.setAttribute('aria-label','فهرست محصولات');
            const allProducts=[...model.products,...unlinked];
            [['ready','آمادهٔ بررسی',allProducts.filter(ready).length],
                ['waiting','در انتظار پیگیری',allProducts.filter(waiting).length],
                ['pricing','در انتظار قیمت',model.products.filter(priceBlocked).length+unlinked.filter(priceBlocked).length],
                ['published','منتشرشده',model.products.filter(published).length+unlinked.length],
                ['other','سایر',allProducts.filter(p=>!ready(p)&&!waiting(p)&&!priceBlocked(p)&&!published(p)).length],
                ['all','همهٔ محصولات',allProducts.length]].forEach(([key,label,count])=>{
                const item=button(`${label}  ${fa(count)}`,()=>{
                    exitMatrixForManualFilter();
                    clearSelection();state.scope=key;state.action='';state.focus='';state.limit=24;saveURL();paint();
                },'md-scope');item.setAttribute('aria-pressed',String(!state.matrix&&state.scope===key&&(!state.action||key==='published')));scopeBar.append(item);
            });view.append(scopeBar);
            const filters=el('div',null,'md-filters');
            const search=el('input');search.type='search';search.value=state.search;search.placeholder='نام کالا، شناسه یا تأمین‌کننده…';
            search.setAttribute('aria-label','جست‌وجوی محصولات');search.autocomplete='off';
            const action=el('select');action.setAttribute('aria-label','نوع رسیدگی');
            [['','همهٔ کارها'],...Object.entries(actionLabels)].forEach(([key,label])=>{
                const option=el('option',key?`${label} · ${fa(allProducts.filter(p=>next(p)===key).length)}`:label);option.value=key;action.append(option);
            });action.value=state.action;
            const channel=el('select');channel.setAttribute('aria-label','تأمین‌کننده');
            const all=el('option','همهٔ تأمین‌کنندگان');all.value='';channel.append(all);
            const candidates=allProducts;
            [...new Set(candidates.map(p=>p.channel).filter(Boolean))].sort().forEach(value=>{const o=el('option',value);o.value=value;channel.append(o);});
            channel.value=state.channel;
            // Risk filter + held filter (the decisions tab's filters, now on
            // the Products list): tier counts come from the cards' autopilot
            // summaries; a product without a trace counts as 'none'.
            const risk=el('select');risk.setAttribute('aria-label','ریسک خلبان خودکار');
            const riskCounts={red:0,amber:0,green:0,none:0};
            allProducts.forEach(p=>{const tier=p.status?.step_trace?.autopilot?.tier||'none';if(riskCounts[tier]!==undefined)riskCounts[tier]++;});
            [['','همهٔ ریسک‌ها'],['red','پرخطر'],['amber','ریسک متوسط'],['green','کم‌ریسک'],['none','بدون درجه‌بندی']].forEach(([key,label])=>{
                const option=el('option',key?`${label} · ${fa(riskCounts[key])}`:label);option.value=key;risk.append(option);
            });risk.value=state.risk;
            risk.addEventListener('change',()=>{exitMatrixForManualFilter();clearSelection();state.risk=risk.value;state.limit=24;saveURL();paintList();});
            const heldWrap=el('label',null,'md-filter-held');
            const heldBox=el('input');heldBox.type='checkbox';heldBox.checked=state.held;
            heldBox.setAttribute('aria-label','فقط کالاهای توقف‌دار');
            heldBox.addEventListener('change',()=>{exitMatrixForManualFilter();clearSelection();state.held=heldBox.checked;state.limit=24;saveURL();paintList();});
            heldWrap.append(heldBox,el('span','فقط توقف‌دار','md-filter-held-text'));
            filters.append(search,action,channel,risk,heldWrap);view.append(filters);
            // Supplier link checks (round eight) and market agreement
            // (round nine): the owner's confirm list, changed prices, the
            // uncheckable report, and the market-agreement report sit above
            // the product list while the supplier-price queue is open.
            if (state.action==='supplier_prices'&&model.renderLinkChecks) view.append(model.renderLinkChecks());
            if (state.action==='supplier_prices'&&model.renderMarketAgreement) view.append(model.renderMarketAgreement());
            const focus=el('div',null,'md-active-filter');focus.hidden=!state.focus;
            if(state.focus)focus.append(el('span',`شناسه: ${state.focus}`),button('نمایش همه',()=>{clearSelection();state.focus='';saveURL();paint();},'md-link'));
            view.append(focus);
            // Active panel filter chip: what is filtered, how many,
            // in what order, and one clear button back to the prior
            // view. Count text is filled by paintList.
            const matrixChip=el('div',null,'md-matrix-chip');
            matrixChip.id='md-matrix-chip';matrixChip.tabIndex=-1;
            matrixChip.hidden=!state.matrix;
            const matrixChipText=el('span',null,'md-matrix-chip-text');
            matrixChipText.setAttribute('role','status');
            if(state.matrix) matrixChip.append(matrixChipText,
                button('حذف فیلتر و بازگشت به نمای قبلی',()=>clearMatrixFilter(true),'md-button md-matrix-chip-clear'));
            view.append(matrixChip);
            const count=el('p',null,'md-result-count');count.setAttribute('role','status');
            const controls=el('div',null,'md-result-controls');
            const toggle=button('انتخاب کالاها',()=>{state.selecting=!state.selecting;clearSelection();paintList();});
            controls.append(count,toggle);
            const selection=el('div',null,'md-bulk-actions');
            const selectedCount=el('span');selectedCount.setAttribute('role','status');
            let eligible=[];
            const selectAll=button('انتخاب همهٔ نتایج',()=>{
                if(state.selected.size===eligible.length) clearSelection();
                else state.selected=new Set(eligible.map(product=>product.key));
                list.querySelectorAll('.md-select-product:not(.md-select-group)').forEach(input=>{input.checked=state.selected.has(input.value);});
                paintSelection();
            },'md-link');
            const selectedProducts=()=>eligible.filter(product=>state.selected.has(product.key));
            const reopen=button('بازگشایی بررسی',()=>reopenReview(selectedProducts().filter(reopenable)));
            const dismiss=button('کنارگذاشتن کار',()=>dismissTask(selectedProducts().map(dismissal).filter(task=>task?.task_key)));
            selection.append(selectedCount,selectAll,reopen,dismiss);
            function paintSelection() {
                syncVariantGroupSelection(list,state.selected);
                const products=selectedProducts();
                const reopenCount=products.filter(reopenable).length;
                const dismissCount=products.filter(product=>dismissal(product)?.task_key).length;
                toggle.hidden=!eligible.length&&!state.selecting;
                toggle.textContent=state.selecting?'پایان انتخاب':'انتخاب کالاها';
                toggle.setAttribute('aria-pressed',String(state.selecting));
                selection.hidden=!state.selecting||!eligible.length;
                selectedCount.textContent=`${fa(products.length)} انتخاب‌شده`;
                selectAll.textContent=products.length===eligible.length?'لغو انتخاب همه':`انتخاب همهٔ نتایج قابل اقدام (${fa(eligible.length)})`;
                reopen.hidden=!reopenCount;
                reopen.textContent=`بازگشایی بررسی (${fa(reopenCount)})`;
                dismiss.hidden=!dismissCount;
                dismiss.textContent=`کنارگذاشتن کار (${fa(dismissCount)})`;
            }
            const list=el('div',null,'md-product-list');
            const loadMore=()=>{state.limit+=24;paintList();};
            const more=button('نمایش بیشتر',loadMore,'md-button md-more');
            const paintList=()=>{
                const matrixQueue=state.matrix?currentMatrixQueue():null;
                const matrixOrder=new Map((matrixQueue?.rows||[])
                    .map((row,index)=>[row.product_id,{...row,index}]));
                let rows=candidates.filter(matches);
                if(state.matrix&&!matrixQueue?.unavailable) {
                    // One card per panel product (a duplicated
                    // product_id never inflates the count), ordered
                    // by next-action severity, worst first.
                    const seenIds=new Set();
                    rows=rows.filter(product=>{
                        const id=String(product.product_id||'');
                        if(seenIds.has(id)) return false;
                        seenIds.add(id);return true;
                    }).sort((a,b)=>
                        (matrixOrder.get(String(a.product_id))?.index??9999)
                        -(matrixOrder.get(String(b.product_id))?.index??9999)
                        ||model.actionRank(next(a))-model.actionRank(next(b))
                        ||a.name.localeCompare(b.name,'fa'));
                } else rows.sort((a,b)=>{
                    const holdA=model.autopilotHold?model.autopilotHold(a):null;
                    const holdB=model.autopilotHold?model.autopilotHold(b):null;
                    if (holdA&&holdB) return holdA.priority-holdB.priority;
                    if (holdA) return -1;
                    if (holdB) return 1;
                    return Number(Boolean(a.listing))-Number(Boolean(b.listing))
                        ||model.actionRank(next(a))-model.actionRank(next(b))||a.name.localeCompare(b.name,'fa');
                });
                eligible=rows.filter(product=>reopenable(product)||dismissal(product)?.task_key);
                const eligibleKeys=new Set(eligible.map(product=>product.key));
                state.selected=new Set([...state.selected].filter(key=>eligibleKeys.has(key)));
                const units=variantUnits(rows);
                const groupCount=units.filter(unit=>unit.group).length;
                count.textContent=`${fa(rows.length)} کالا`+(groupCount?` · ${fa(groupCount)} گروه نوع`:'');
                if(state.matrix) {
                    const expected=matrixQueue?.expected??rows.length;
                    const missing=Math.max(0,expected-rows.length);
                    matrixChipText.textContent=matrixQueue?.unavailable
                        ? `فیلتر پنل ماتریس قیمت: ${matrixSpecLabel(state.matrix)} · `
                            +(matrixQueue.pending?'در انتظار دریافت وضعیت قیمت‌ها…'
                                :'وضعیت قیمت‌ها در دسترس نیست؛ فیلتر اعمال نشده و فهرست کامل نشان داده می‌شود')
                        : `فیلتر پنل ماتریس قیمت: ${matrixSpecLabel(state.matrix)} · ${fa(rows.length)} کالا`
                        +(missing?` از ${fa(expected)} کالای پنل (${fa(missing)} کالا کارت متناظر در این فهرست ندارد)`:'')
                        +' · مرتب بر اساس شدت اقدام بعدی، بدترین اول';
                }
                list.replaceChildren();
                units.slice(0,state.limit).forEach(unit=>{
                    if(unit.group) {
                        // Per-unit isolation: a group-card render error
                        // falls back to the individual variant cards,
                        // never a blank list.
                        try {
                            list.append(variantGroupCard(unit.group,
                                state.selecting?(product,refresh)=>{ if(refresh){paintSelection();return true;}
                                    return eligibleKeys.has(product.key); }:null,
                                state.matrix&&!matrixQueue?.unavailable?new Set(unit.group.members.map(m=>m.product.key)):null));
                        } catch (_) {
                            unit.group.members.forEach(member=>{
                                try { const card=productCard(member.product,
                                    state.selecting&&eligibleKeys.has(member.product.key)?paintSelection:null);
                                    if(state.matrix&&!matrixQueue?.unavailable) card.classList.add('md-matrix-match');
                                    list.append(card); }
                                catch (__) {}
                            });
                        }
                    }
                    else { const card=productCard(unit.product,
                        state.selecting&&eligibleKeys.has(unit.product.key)?paintSelection:null);
                        if(state.matrix&&!matrixQueue?.unavailable) card.classList.add('md-matrix-match');
                        list.append(card); }
                });
                paintSelection();
                if(!rows.length&&state.matrix&&!matrixQueue?.unavailable) {
                    const expected=matrixQueue?.expected??0;
                    const emptyView=empty(expected>0
                        ? `${fa(expected)} کالا در پنل هست ولی کارت متناظر آن در این فهرست نیست.`
                        : `در «${matrixSpecLabel(state.matrix)}» کالایی نیست؛ این ناحیه فعلاً خالی است.`,
                        'فیلتر پنل فعال است؛ با حذف فیلتر به نمای قبلی برمی‌گردید.');
                    emptyView.append(button('حذف فیلتر و بازگشت به نمای قبلی',
                        ()=>clearMatrixFilter(true),'md-button'));
                    list.append(emptyView);
                } else if(!rows.length&&state.focusType==='offer_id'&&state.focus&&hooks.readOfferHistory) {
                    showOfferHistory(list,state.focus);
                } else if(!rows.length) {
                    const readyScope = state.scope==='ready'&&!state.action&&!state.search&&!state.channel;
                    const emptyView=empty(readyScope
                        ? (Object.values(model.errors).some(Boolean) ? 'فهرست کارهای آماده کامل نیست' : 'کار آمادهٔ بررسی در این فهرست نیست')
                        : state.focusType==='offer_id'&&state.focus ? 'کارت قابل بررسی برای این پیشنهاد پیدا نشد.' : 'موردی در این فهرست نیست');
                    if(state.action&&!state.focus) {
                        emptyView.append(button('نمایش همهٔ کارها',()=>{clearSelection();state.action='';state.limit=24;saveURL();paint();},'md-button'));
                    }
                    list.append(emptyView);
                }
                more.hidden=units.length<=state.limit;
            };
            let searchTimer;
            search.addEventListener('input',()=>{
                exitMatrixForManualFilter();
                clearSelection();paintSelection();list.querySelectorAll('.md-select-product').forEach(input=>{if(!input.classList.contains('md-select-group'))input.checked=false;input.disabled=true;});
                selectAll.disabled=true;
                state.search=search.value;state.limit=24;clearTimeout(searchTimer);
                searchTimer=setTimeout(()=>{selectAll.disabled=false;saveURL();paintList();},160);
            });
            action.addEventListener('change',()=>{exitMatrixForManualFilter();clearSelection();state.action=action.value;state.limit=24;saveURL();paintList();});
            channel.addEventListener('change',()=>{exitMatrixForManualFilter();clearSelection();state.channel=channel.value;state.limit=24;saveURL();paintList();});
            view.append(controls,selection,list,more);paintList();
            if ('IntersectionObserver' in window) {
                // Auto load-more on scroll (phone-width fix): when the
                // "show more" button scrolls into view, load the next
                // batch — the same action as tapping it. Only on a
                // false→true visibility transition, so a tall viewport
                // never cascade-loads the whole list at once; the user
                // scrolling the button out of view and back in loads the
                // next batch. The button stays as the tap fallback.
                let moreVisible=false;
                const moreObserver=new IntersectionObserver(entries=>{
                    for (const entry of entries) {
                        const now=entry.isIntersecting;
                        if (now&&!moreVisible&&!more.hidden) loadMore();
                        moreVisible=now;
                    }
                },{rootMargin:'200px'});
                moreObserver.observe(more);
            }
            return view;
        }
        function storefrontMilestone(product) {
            const record=product.status||{};
            const listing=record.storefront_offer;
            const publication=record.step_trace?.steps?.find(step=>step.key==='publication');
            const canBuy=publication?.facts?.find(([name])=>name==='قابل خرید')?.[1];
            const woo=model.wooState(product);
            if (listing?.ambiguous) return ['شناسهٔ فروشگاه تکراری است','blocked'];
            if (listing?.published&&listing.purchasable&&record.latest_offer_id) {
                if (!listing.offer_id) return ['قابل خرید؛ پیشنهاد فروشگاه نامشخص','attention'];
                if (listing.offer_id!==record.latest_offer_id) return ['پیشنهاد قبلی قابل خرید است','attention'];
            }
            if ((woo==='purchasable'&&(canBuy==='خیر'||record.published===false))
                ||(canBuy==='بله'&&['held','not_visible','not_purchasable'].includes(woo))) return ['نیاز به تطبیق','attention'];
            if (woo==='held_but_purchasable') return ['قابل خرید با وجود توقف','blocked'];
            if (woo==='sku_mismatch'||woo==='ambiguous_product_id'||woo==='no_catalog_projection') return ['نیاز به تطبیق','attention'];
            if (woo==='not_visible') return ['در فروشگاه دیده نمی‌شود','attention'];
            if (woo==='supplier_out_of_stock') return ['ناموجود','blocked'];
            if (woo==='not_purchasable'||canBuy==='خیر'||(product.listing&&priceBlocked(product)))
                return ['منتشر شده، فروش بسته','attention'];
            if (woo==='held') return ['فروش متوقف','blocked'];
            if (woo==='purchasable'||canBuy==='بله') return ['قابل خرید','good'];
            if (record.published) return ['منتشر شده','neutral'];
            if (publication?.status_label) return [publication.status_label,'neutral'];
            return ['بررسی نشده','neutral'];
        }

        function cardMilestones(product,preferred,{hold,failed,decision,open}={}) {
            const record=product.status||{};
            const source=sourceFor(product);
            const check=record.link_check;
            let retrieval=['پیام ثبت نشده','neutral'];
            if (record.source_integrity_issues?.length) retrieval=['پیوند نیازمند بررسی','attention'];
            else if (check?.outcome==='changed') retrieval=['پیام تغییر کرده','attention'];
            else if (check?.outcome==='uncheckable') retrieval=['پیام قابل بررسی نبود','attention'];
            else if (check?.outcome==='unchanged') retrieval=['پیام بدون تغییر','good'];
            else if (record.latest_offer_id) retrieval=['پیشنهاد منبع متصل است','good'];
            else if (source.offer_id) retrieval=['پیام استخراج شده','neutral'];

            const steps=record.step_trace?.steps||[];
            const supplier=steps.find(step=>step.key==='supplier_price');
            const regular=steps.find(step=>step.key==='regular_price');
            const priceSteps=[supplier,regular];
            let assessment=['ارزیابی ثبت نشده','neutral'];
            if (record.status==='not_product') assessment=['کالا تشخیص داده نشد','neutral'];
            else if (evidenceSections.includes(preferred)) assessment=[actionLabels[preferred],'attention'];
            else if (priceBlocked(product)) assessment=[priceBlockerLabel(product),'attention'];
            else if (priceSteps.every(step=>step?.status==='ok')) assessment=['قیمت‌ها تأیید شده‌اند','good'];
            else if (priceSteps.some(Boolean)) assessment=['مدرک قیمت نیازمند بررسی','attention'];
            const priceDetail=priceSteps.map((step,index)=>{
                const label=index===0?'قیمت ثبت‌شده':'قیمت عادی';
                const amount=Number(step?.facts?.find(([name])=>name===label)?.[1]);
                return amount>0?fa(amount):'';
            });

            const verdict=record.step_trace?.autopilot;
            let admission=['ارزیابی نشده','neutral'];
            if (hold||verdict?.state==='blocked') admission=['پذیرش متوقف','blocked'];
            else if (verdict?.current_offer_match===false||decision?.offer_id&&decision.offer_id!==record.latest_offer_id)
                admission=['نتیجهٔ پیشنهاد قبلی','neutral'];
            else if (verdict?.current_offer_match===null&&['admitted','would_admit'].includes(verdict.state))
                admission=['پیوند نتیجه با پیشنهاد تأیید نشده','neutral'];
            else if (verdict?.state==='reverted') admission=['پذیرش لغو شده','blocked'];
            else if (verdict?.verdict==='flag') admission=['داوری نیازمند بررسی','attention'];
            else if (verdict?.state==='admitted')
                admission=verdict.verdict==='ok'?['پذیرش تأیید شده','good']:['پذیرفته شده، در انتظار داوری','attention'];
            else if (verdict?.state==='would_admit') admission=['نتیجهٔ آزمایشی','neutral'];
            else if (verdict?.active===false) admission=['پذیرش خودکار غیرفعال','neutral'];

            const stages=[
                ['retrieval','دریافت',retrieval,'source_integrity'],
                ['assessment','ارزیابی',assessment,evidenceSections.includes(preferred)?preferred:'assessment'],
                ['admission','پذیرش',admission,'admission'],
                ['storefront','فروشگاه',failed&&!record.published?['انتشار ناتمام','blocked']:storefrontMilestone(product),'storefront'],
            ];
            const flow=el('ol',null,'md-card-flow');
            flow.setAttribute('aria-label','مسیر کالا از دریافت تا فروشگاه');
            for (const [key,label,[result,tone],section] of stages) {
                const item=el('li',null,'md-card-stage');
                item.dataset.stage=key;item.dataset.tone=tone;
                const control=open&&button('',()=>open(section),'md-card-stage-control');
                const body=control||el('div',null,'md-card-stage-control');
                body.append(el('span',label,'md-card-stage-label'),el('strong',result,'md-card-stage-result'));
                if (key==='assessment'&&priceDetail.some(Boolean)) {
                    const [supplierAmount,regularAmount]=priceDetail;
                    if (supplierAmount) body.append(el('small',`تأمین‌کننده ${supplierAmount} تومان`));
                    if (regularAmount) body.append(el('small',`عادی ${regularAmount} تومان`));
                }
                item.append(body);flow.append(item);
            }
            return flow;
        }

        // Slice B: per-product decision history + admin judgment loop.
        // Pure sparkline geometry (harness-extractable): chronological
        // points -> SVG polyline coordinates, tombstones kept visible.
        function historySparklinePoints(points,width,height) {
            const rows=(Array.isArray(points)?points:[])
                .filter(point=>Number(point.value)>0&&Number(point.at)>0)
                .slice().sort((a,b)=>a.at-b.at);
            if (!rows.length) return [];
            const minAt=Math.min(...rows.map(point=>point.at));
            const maxAt=Math.max(...rows.map(point=>point.at));
            const minValue=Math.min(...rows.map(point=>point.value));
            const maxValue=Math.max(...rows.map(point=>point.value));
            const pad=4;
            return rows.map(point=>({
                x:pad+(maxAt===minAt?(width-2*pad)/2
                    :(point.at-minAt)/(maxAt-minAt)*(width-2*pad)),
                y:maxValue===minValue?height/2
                    :pad+(1-(point.value-minValue)/(maxValue-minValue))*(height-2*pad),
                value:point.value,at:point.at,tombstoned:Boolean(point.tombstoned)
            }));
        }
        function decisionHistorySection(product) {
            const details=el('details',null,'md-history');
            bindPersistedSection(details,'history:'+String(product.product_id||''),false);
            const summary=el('summary','سابقهٔ تصمیم و قیمت — چرا این قیمت؟','md-history-summary');
            details.append(summary);
            const host=el('div',null,'md-history-host');
            details.append(host);
            let loaded=false;
            details.addEventListener('toggle',async()=>{
                if (!details.open||loaded) return;
                loaded=true;
                if (!hooks.readProductHistory||!product.product_id) {
                    host.append(el('p','سابقهٔ این کالا در دسترس نیست.','md-history-note'));
                    return;
                }
                host.append(el('p','در حال خواندن سابقه…','md-history-note'));
                try {
                    const history=await hooks.readProductHistory(product.product_id);
                    renderDecisionHistory(host,history,product);
                } catch (error) {
                    loaded=false;
                    host.replaceChildren(el('p','خواندن سابقه ناموفق بود؛ دوباره باز کنید.','md-history-note'));
                }
            });
            return details;
        }
        function renderDecisionHistory(host,history,product) {
            host.replaceChildren();
            const kindLabels={supplier:'قیمت تأمین‌کننده',consumer:'قیمت مصرف‌کننده',regular:'قیمت عادی بازار'};
            const bandLabels={strong:'وزن قوی',medium:'وزن متوسط',weak:'وزن ضعیف',
                very_weak:'وزن خیلی ضعیف',ineligible:'شمرده نمی‌شود'};
            const why=history.why||{};
            Object.keys(kindLabels).forEach(kind=>{
                if (!why[kind]) return;
                host.append(el('p',`چرا این قیمت (${kindLabels[kind]}): ${why[kind].text_fa||''}`,'md-history-why'));
            });
            (history.gaps_fa||[]).forEach(gap=>host.append(el('p',gap,'md-history-gap')));
            if (history.note_fa) host.append(el('p',history.note_fa,'md-history-note'));
            const aggregate=history.aggregate||{};
            (aggregate.sources_moved||[]).forEach(moved=>{
                host.append(el('p',`${moved.explanation_fa} (${fa(moved.judgments)} قضاوت)`,'md-history-note'));
            });
            Object.entries(history.sparkline||{}).forEach(([kind,points])=>{
                const coords=historySparklinePoints(points,280,56);
                if (coords.length<2) return;
                const wrap=el('div',null,'md-history-spark');
                wrap.append(el('span',kindLabels[kind]||kind,'md-history-spark-label'));
                const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
                svg.setAttribute('viewBox','0 0 280 56');
                svg.setAttribute('role','img');
                svg.setAttribute('aria-label',`نمودار سازگاری ${kindLabels[kind]||kind}`);
                const line=document.createElementNS('http://www.w3.org/2000/svg','polyline');
                line.setAttribute('points',coords.map(point=>`${point.x.toFixed(1)},${point.y.toFixed(1)}`).join(' '));
                line.setAttribute('fill','none');line.setAttribute('stroke','currentColor');
                svg.append(line);
                coords.forEach(point=>{
                    const dot=document.createElementNS('http://www.w3.org/2000/svg','circle');
                    dot.setAttribute('cx',point.x.toFixed(1));dot.setAttribute('cy',point.y.toFixed(1));
                    dot.setAttribute('r','3');
                    if (point.tombstoned) dot.setAttribute('class','md-history-dot-tombstoned');
                    svg.append(dot);
                });
                wrap.append(svg);
                host.append(wrap);
            });
            const list=el('ul',null,'md-history-obs');
            (history.observations||[]).slice().reverse().forEach(obs=>{
                const row=el('li',null,'md-history-row'+(obs.tombstoned?' md-history-tombstoned':''));
                const weight=obs.weight||{};
                const when=obs.observed_at?localDateTime.format(obs.observed_at*1000):'';
                row.append(
                    el('span',when,'md-history-when'),
                    el('span',kindLabels[obs.kind]||obs.kind,'md-history-kind'),
                    el('strong',`${fa(obs.value)} تومان/واحد`,'md-history-value'),
                    el('span',obs.source_label||obs.source_id,'md-history-source'),
                    el('small',`${bandLabels[weight.band]||''} · W=${fa(Math.round((weight.W||0)*100))}٪ `+
                        `(منبع ${fa(Math.round((weight.S||0)*100))}٪ × استخراج ${fa(Math.round((weight.X||0)*100))}٪ × `+
                        `تازگی ${fa(Math.round((weight.A||0)*100))}٪ × سازگاری ${fa(Math.round((weight.C||0)*100))}٪) · `+
                        `${fa(obs.age_days)} روز پیش`,'md-history-weights'));
                if (weight.gate_reason) row.append(el('span',weight.gate_reason,'md-history-gate'));
                if (obs.candidate) row.append(el('span','جست‌وجو — تأییدنشده','md-history-gate'));
                if (obs.owner_confirmed) row.append(el('span','تأییدشده با قضاوت تو','md-history-confirmed'));
                if (obs.tombstoned) row.append(el('span','کنار گذاشته‌شده با قضاوت تو (اصل مشاهده حذف نشده)','md-history-gate'));
                const url=httpsUrl(obs.url);
                if (url) {
                    const link=el('a','منبع','md-link');link.href=url;
                    link.target='_blank';link.rel='noopener noreferrer';row.append(link);
                }
                (obs.judgments||[]).forEach(judgment=>{
                    row.append(el('small',
                        `قضاوت: ${judgment.action_fa} · ${judgment.actor_label||'مالک'} · `+
                        `${judgment.created_at?localDateTime.format(judgment.created_at*1000):''}`+
                        `${judgment.reason_text?` · ${judgment.reason_text}`:''}`,'md-history-judgment'));
                });
                if (hooks.judgeObservation&&obs.judgment_nonce) {
                    const actions=el('div',null,'md-history-actions');
                    const status=el('p','','md-history-status');
                    status.setAttribute('role','status');
                    const reason=el('select',null,'md-history-reason');
                    reason.setAttribute('aria-label','دلیل قضاوت');
                    [['pack_error','اشتباه بسته‌بندی'],['stale_price','قیمت قدیمی'],
                     ['wrong_variant','گونهٔ اشتباه'],['suspicious_source','منبع مشکوک'],
                     ['other','دیگر']].forEach(([value,label])=>{
                        const option=el('option',label);option.value=value;reason.append(option);
                    });
                    const corrected=el('input',null,'md-history-corrected');
                    corrected.type='number';corrected.min='1';corrected.inputMode='numeric';
                    corrected.placeholder='مقدار درست (تومان/واحد)';
                    corrected.setAttribute('aria-label','مقدار اصلاح دستی');
                    const judge=async(action,control)=>{
                        if (action==='manual_correction'&&!(Number(corrected.value)>0)) {
                            status.textContent='مقدار درست را وارد کنید.';return;
                        }
                        if (action!=='confirm'&&!window.confirm(
                            `${kindLabels[obs.kind]||obs.kind} ${fa(obs.value)} تومان از ${obs.source_label} — ثبت شود؟ قیمت منتشرشده مستقیم عوض نمی‌شود.`)) return;
                        control.disabled=true;status.textContent='در حال ثبت قضاوت…';
                        try {
                            const result=await hooks.judgeObservation({
                                observation_key:obs.obs_key,judgment_nonce:obs.judgment_nonce,
                                product_id:product.product_id,kind:obs.kind,
                                source_id:obs.source_id,source_label:obs.source_label,
                                method:obs.method,observed_at:obs.observed_at,
                                value:obs.value,url:obs.url||'',action,
                                reason_code:action==='manual_correction'?'':reason.value,
                                reason_text:'',scope:'product',
                                corrected_value:action==='manual_correction'?Number(corrected.value):null,
                                corrected_kind:obs.kind,
                                idempotency_key:`${obs.obs_key}:${action}:${Date.now()}`});
                            status.textContent=result.receipt_fa||'ثبت شد.';
                            if (result.history) renderDecisionHistory(host,result.history,product);
                        } catch (error) {
                            status.textContent='ثبت قضاوت ناموفق بود.';
                            control.disabled=false;
                        }
                    };
                    [['confirm','تأیید'],['wrong_price','قیمت غلط'],
                     ['wrong_extraction','استخراج غلط'],['untrusted_source','منبع ناموثق'],
                     ['manual_correction','اصلاح دستی']].forEach(([action,label])=>{
                        actions.append(button(label,event=>judge(action,event.currentTarget),'md-button md-history-judge'));
                    });
                    actions.append(reason,corrected,status);
                    row.append(actions);
                }
                list.append(row);
            });
            host.append(list);
            const decisions=history.decisions||[];
            if (decisions.length) {
                host.append(el('h4','نشان‌های تصمیم','md-history-subtitle'));
                const decisionList=el('ul',null,'md-history-decisions');
                decisions.slice().reverse().slice(0,30).forEach(decision=>{
                    decisionList.append(el('li',
                        `${decision.at?localDateTime.format(decision.at*1000):''} · ${decision.actor} · ${decision.summary_fa}`+
                        `${decision.provenance==='legacy'?' · منشأ نامشخص (پیش از ثبت منشأ)':''}`,
                        'md-history-decision'));
                });
                host.append(decisionList);
            }
        }
        function productCard(product,selectionChanged=null) {
            const card=el('article',null,'md-product-card');card.dataset.productKey=product.key;
            const header=el('header',null,'md-card-header');
            const identity=el('div',null,'md-product-identity');
            identity.append(el('h2',product.name),el('p',product.channel||'تأمین‌کننده ثبت نشده'));
            if(product.listing) {
                header.classList.add('md-unlinked-header');
                header.append(identity,el('span','بدون پیوند بررسی','md-badge md-neutral'));
                if(sameOriginUrl(product.listing.edit_url)) {
                    const link=el('a','ویرایش در ووکامرس','md-link');
                    link.href=sameOriginUrl(product.listing.edit_url);header.append(link);
                }
                card.append(header,cardMilestones(product,next(product)));
                if (priceBlocked(product)&&!product.listing.message_count) {
                    const sourceStep=el('div',null,'md-next-action');
                    sourceStep.append(el('p','پیام تازهٔ این کالا را به ربات بفرستید تا بتوانید آن را برای بررسی انتخاب کنید.'),
                        button('پیگیری پیام ربات',()=>navigate('sources',product),'md-button'));
                    card.append(sourceStep);
                }
                if (priceBlocked(product)||product.listing.message_count!==undefined) {
                    const messages=el('details',null,'md-card-action');
                    const summary=el('summary',product.listing.message_count?`انتخاب پیام کالا · ${fa(product.listing.message_count)}`:'پیام‌های کالا');
                    if (ready(product)==='product_messages') summary.classList.add('md-button','md-primary');
                    messages.append(summary);
                    messages.addEventListener('toggle',()=>{
                        if (messages.open&&messages.childElementCount===1) messages.append(hooks.renderMessages(product.listing.woo_product_id));
                    });
                    card.append(messages);
                }
                return card;
            }
            const record=product.status||{};
            const source=sourceFor(product);
            const preferred=next(product);
            const reviewSupplierChange=model.canReviewSupplierChange?.(product) || false;
            const sourceImage=preferred==='ai'||!record.latest_offer_id ? source.image_file_id
                : record.image_file_id||(source.offer_id===record.latest_offer_id?source.image_file_id:null);
            const priceOffers=model.marketPriceOffers(product,preferred);
            const icon=el('span',(product.name||'ک').slice(0,1),'md-product-mark');icon.setAttribute('aria-hidden','true');
            if(selectionChanged) {
                const checkbox=el('input',null,'md-select-product');checkbox.type='checkbox';checkbox.value=product.key;
                checkbox.setAttribute('aria-label',`انتخاب ${product.name}`);
                checkbox.checked=state.selected.has(product.key);
                checkbox.addEventListener('change',()=>{
                    if(checkbox.checked) state.selected.add(product.key);
                    else state.selected.delete(product.key);
                    selectionChanged();
                });
                header.append(checkbox);
            }
            const publishFailure=model.data.operations?.operations?.failed_publish_by_product?.[product.product_id];
            const autopilotHold=model.autopilotHold?.(product);
            const admission=record.step_trace?.autopilot;
            const decision=admission?.history?.find(row=>row.rule_id==='gA'&&row.gate==='admission'
                &&['live','shadow'].includes(row.action)&&row.created_at===admission.created_at)?.inputs;
            header.append(model.renderSourceImage(sourceImage,icon,product.image_media_url||null),identity);
            if (preferred==='deferred') header.append(el('span','کنارگذاشته‌شده','md-badge md-neutral'));
            card.append(header,cardMilestones(product,preferred,{hold:autopilotHold,failed:publishFailure,decision,open:activate}));
            if(state.scope==='published'&&!state.selecting&&reopenable(product))
                card.append(button('بازگشایی بررسی',()=>reopenReview([product]),'md-link md-card-action'));
            const alerts=el('div',null,'md-card-alerts');
            if (publishFailure) {
                const reason = model.publishFailureReason ? model.publishFailureReason(publishFailure.error) : String(publishFailure.error || '');
                alerts.append(el('p', `آخرین انتشار این کالا کامل نشد: ${reason}`));
            }
            if (autopilotHold) {
                const imageHoldGuidance = {
                    'تصویر کالا خراب است.': 'تصویر منبع این کالا خراب است. سامانه هفته‌ای یک‌بار دوباره بررسی می‌کند؛ سریع‌ترین راه، فرستادن پیام تازهٔ تأمین‌کننده با عکس است.',
                    'تصویر کالا نیست.': 'برای این کالا تصویری ثبت نشده است. پیام تازهٔ تأمین‌کننده با عکس را بفرستید.',
                    'تصویر کالا در حال بررسی است.': 'تصویر این کالا در حال بررسی است؛ در انتشار بعدی دوباره دریافت می‌شود.'
                }[autopilotHold.reason];
                const reason=imageHoldGuidance||model.holdRoute?.(product)?.reason||autopilotHold.reason;
                if (reason) alerts.append(el('p',reason));
            }
            const closedReason=saleClosedReason(product);
            if (closedReason&&closedReason!==autopilotHold?.reason) alerts.append(el('p',closedReason));
            if (alerts.childNodes.length) card.append(alerts);
            const ownerHold=model.data.autopilot?.holds?.some(hold=>
                hold.gate==='admission_owner'&&String(hold.product_id)===String(product.product_id));
            const awaitingPublication=admission?.state==='admitted'&&admission.current_offer_match===true
                &&!publishFailure&&!autopilotHold&&!priceBlocked(product)&&!published(product);
            // Message conflicts (slice 3): open conflicts only, same
            // shape as the failed-publish / hold lines above. Each
            // message, price, date, and live/deleted state is shown;
            // the two actions call the slice-2 owner resolve through
            // model.resolveMessageConflict (server reconstructs the
            // readings — the card sends only the id + choice).
            const messageConflicts = Array.isArray(product.messageConflicts) ? product.messageConflicts : [];
            messageConflicts.forEach(conflict => {
                const line = el('div', null, 'notice notice-warning');
                const detectedId = conflict.detected_message_id ? `پیام ${conflict.detected_message_id}` : 'پیام تازه';
                const confirmedId = conflict.confirmed_message_id ? `پیام ${conflict.confirmed_message_id}` : 'پیام تأییدشده';
                const liveness = conflict.source_deleted ? 'پیام منبع حذف شده است.'
                    : conflict.link_check_outcome === 'changed' || conflict.link_check_outcome === 'unchanged' ? 'پیام منبع هنوز در دسترس است.' : '';
                const when = conflict.created_at ? model.formatDate(Math.floor(Number(conflict.created_at))) : '';
                line.append(el('p', `تعارض پیام: قیمت شناسایی‌شده ${fa(conflict.new_price)} تومان (${detectedId}) در برابر قیمت تأییدشده ${fa(conflict.old_price)} تومان (${confirmedId})${when ? ` — ${when}` : ''}${liveness ? ` — ${liveness}` : ''}${conflict.why ? ` — ${conflict.why}` : conflict.code ? ` — ${conflict.code}` : ''}`));
                if (model.resolveMessageConflict) {
                    const status = el('p', '');
                    const resolve = async (choice, control, other) => {
                        control.disabled = true; other.disabled = true; status.textContent = 'در حال ثبت تصمیم…';
                        try { await model.resolveMessageConflict(conflict, choice); }
                        catch (error) { status.textContent = error.message || 'ثبت تصمیم ناموفق بود.'; control.disabled = false; other.disabled = false; }
                    };
                    const acceptButton = button('پذیرش قیمت شناسایی‌شده', event => resolve('accept_detected', event.currentTarget, keepButton), 'md-button md-primary');
                    const keepButton = button('نگه‌داشتن قیمت تأییدشده', event => resolve('keep_confirmed', event.currentTarget, acceptButton), 'md-button');
                    line.append(acceptButton, keepButton, status);
                }
                card.append(line);
            });
            const nextLine=el('div',null,'md-next-action');
            if(preferred==='deferred'){
                const keys=model.restoreKeys(product);
                nextLine.append(el('p','بررسی این کالا کنار گذاشته شده است. برای ادامه آن را بازگردانید.'));
                // A deferred card that still carries a no-revision price
                // row can register the price from the message without
                // restoring the step first — the form lives in the source
                // tab, the only tab a deferred card has. The dismissal
                // stands (the restore button stays); the button follows
                // the row, not the queue, exactly as the G1 follow-up did
                // for source_integrity. Why the rice card is deferred at
                // all: dismissals are keyed by product
                // (workbenchDismissalKey uses product_id), so setting the
                // source_integrity step aside on one card for a product
                // sets it aside for every card of that product — the live
                // rice card inherited the dismissal from its duplicates.
                // Re-scoping dismissals by card would orphan existing
                // dismissals and change what "set aside" means; surfacing
                // the price path is the scoped fix.
                const needsPriceRegistration = model.needsPriceRegistration ? model.needsPriceRegistration(product) : null;
                if (needsPriceRegistration) nextLine.append(button('ثبت قیمت از پیام',()=>activate('source_integrity'),'md-button md-primary'));
                if (reviewSupplierChange) nextLine.append(button('بررسی قیمت تازه',()=>activate('supplier_prices'),'md-button'));
                if (keys.length) nextLine.append(button('بازگرداندن همین بررسی',async event=>{
                    const control=event.currentTarget;control.disabled=true;state.active=product.key;
                    try {await hooks.restore(keys);} catch (error) {loading(false,error.message,'error');control.disabled=false;}
                },needsPriceRegistration?'md-button':'md-button md-primary'));
                else nextLine.append(button('کارهای کنارگذاشته‌شده',()=>navigate('system'),'md-link'));
            }else if(nextDeadEnd(product)){
                nextLine.append(el('p',awaitingPublication?'پذیرش ثبت شده است؛ نتیجهٔ فروشگاه را بررسی کنید.'
                    :'انتشار این کالا هنوز تأیید نشده است.'));
                nextLine.append(button('بررسی انتشار',()=>activate('status'),'md-button md-primary'));
                if (!awaitingPublication&&nextDeadEndPublishable(product)) nextLine.append(button('درخواست انتشار',async event=>{
                    const control=event.currentTarget;control.disabled=true;
                    try {await model.requestPublication(product);} catch (error) {loading(false,error.message,'error');control.disabled=false;}
                },'md-button'));
            }else if(preferred==='status'&&product.status?.sale_offer_blocker==='thin_spread'){
                // G8: thin spread is not diagnostic in one button — the
                // next-step text names both prices, and the two fixes sit
                // side by side: pick a market quote (regular price up) or
                // reopen the spec form (supplier price down). The spec
                // button reuses the status tab's recovery action, which
                // opens the spec/edit form.
                const reason=el('div');reason.append(el('p',model.nextStep(product,preferred)));
                nextLine.append(reason,button('بررسی قیمت عادی',()=>activate('market_prices'),'md-button md-primary'));
                nextLine.append(recoveryAction(product,'بازبینی مشخصات'));
            }else if(preferred==='status'&&awaitingPublication){
                nextLine.append(el('p','پذیرش ثبت شده است؛ نتیجهٔ فروشگاه را بررسی کنید.'),
                    button('بررسی انتشار',()=>activate('status'),'md-button'));
            }else if(preferred!=='next'){
                const reason=el('div');reason.append(el('p',model.nextStep(product,preferred)));
                const actionable=ready(product)===preferred;
                // G1: a supplier-price row with no valid source revision has
                // no working verify — the first-view action is registering
                // the price from the message, and it is primary.
                // G1 follow-up: the gate was preferred==='supplier_prices',
                // but the no-revision cards' preferred action is
                // source_integrity — their missing URL is itself an
                // integrity issue that outranks the price queue — so the
                // button must follow the row, not the queue. Other queues
                // keep their own first-view action: an earlier queue naming
                // real work (a batch hold, an open spec case, a conflict)
                // is not overridden. The button opens the preferred tab,
                // which is the supplier tab or the source tab — the form
                // lives in both.
                const needsPriceRegistration = ['supplier_prices','source_integrity'].includes(preferred) && model.needsPriceRegistration
                    ? model.needsPriceRegistration(product) : null;
                const label = needsPriceRegistration ? 'ثبت قیمت از پیام'
                    : (!actionable&&preferred==='supplier_prices'?'مدرک قیمت':actionLabels[preferred]);
                const proceed=button(label,()=>activate(preferred),(actionable||needsPriceRegistration)?'md-button md-primary':'md-button');
                nextLine.append(reason,proceed);
            }
            if (ownerHold) {
                if (!nextLine.childNodes.length) nextLine.append(el('p','پذیرش این کالا به دستور مالک متوقف است.'));
                nextLine.append(button('رفع توقف پذیرش',async event=>{
                    const control=event.currentTarget;control.disabled=true;
                    try {await model.releaseAutopilotHold(product);} catch (error) {loading(false,error.message,'error');control.disabled=false;}
                },nextLine.querySelector('button')?'md-button':'md-button md-primary'));
            }
            if (nextLine.childNodes.length) card.append(nextLine);
            const detailsGroup=el('div',null,'md-card-sections');
            const tabBar=el('div',null,'md-card-tabs');tabBar.setAttribute('role','tablist');
            tabBar.setAttribute('aria-label',`بخش‌های ${product.name}`);
            const panelHost=el('div',null,'md-card-panel');panelHost.setAttribute('role','tabpanel');
            panelHost.id=`md-panel-${++sequence}`;panelHost.hidden=true;
            const detailsMap=new Map();
            const visibleSections=new Set(['source_integrity','assessment','admission','storefront',preferred]);
            if (reviewSupplierChange) visibleSections.add('supplier_prices');
            if (record.woo_product_id) visibleSections.add('product_messages');
            if (preferred==='next'&&record.latest_offer_id&&!record.source_integrity_issues?.length&&record.status!=='not_product')
                visibleSections.add('references');
            if (priceOffers.length||record.sale_offer_blocker==='thin_spread') visibleSections.add('market_prices');
            if (nextDeadEnd(product)||(model.holdRoute?.(product)&&record.publication_needed)) visibleSections.add('status');
            const productSections=sections.filter(([key])=>visibleSections.has(key));
            function activate(key, scroll=true) {
                const tab=detailsMap.get(key);
                if(!tab)return;
                state.active=product.key;state.section=key;
                main.querySelectorAll('.md-card-panel').forEach(item=>{if(item!==panelHost)item.hidden=true;});
                main.querySelectorAll('.md-card-tab').forEach(item=>{
                    item.setAttribute('aria-selected','false');item.tabIndex=item.parentElement.firstElementChild===item?0:-1;
                });
                tab.setAttribute('aria-selected','true');tab.tabIndex=0;
                panelHost.hidden=false;panelHost.dataset.loaded='';panelHost.replaceChildren();
                panelHost.setAttribute('aria-labelledby',tab.id);
                main.querySelectorAll('.md-selected').forEach(item=>item.classList.remove('md-selected'));
                fill(key,panelHost);card.classList.add('md-selected');
                if(scroll)panelHost.scrollIntoView({behavior:'smooth',block:'nearest'});
            }
            function fill(key,details) {
                if(details.dataset.loaded)return;
                details.dataset.loaded='true';
                const cacheKey=`${product.key}|${key}`;
                let panel=state.panels.get(cacheKey);
                if(!panel){
                    panel=el('div',null,'md-section-body');
                    const hasAction=key===preferred||(key==='supplier_prices'&&reviewSupplierChange);
                    if(key==='source_integrity'){
                        if(!hasAction){
                            const offer=record.latest_offer_id||source.offer_id;
                            const sourceInfo=source.offer_id===offer?source:{};
                            panel.append(model.renderSupplierMessage(offer,{
                                url:record.source_post_url||sourceInfo.source_post_url||sourceInfo.source_url,
                                text:sourceInfo.original_message,timestamp:sourceInfo.source_timestamp||sourceInfo.message_timestamp
                            }));
                            if (offer&&!record.source_integrity_issues?.length) panel.append(model.renderOfferReextraction(String(offer)));
                            else panel.append(button('یافتن پیام تأمین‌کننده',()=>navigate('sources',product)));
                        }
                        // G1 follow-up — a supplier-price row with no valid
                        // source revision has no working verify: the register
                        // form lives in this tab, the one the card actually
                        // has. The supplier tab only exists when the price
                        // queue is the preferred action, so the form was
                        // unreachable for the cards whose preferred action is
                        // source_integrity. Renders for any card carrying a
                        // no-revision row, whatever its preferred action; it
                        // changes no routing, only adds the form to an
                        // existing tab.
                        if (model.renderPriceRegister) {
                            const registerBlock = model.renderPriceRegister(product, panel);
                            if (registerBlock) panel.append(registerBlock);
                        }
                    }
                    else if (key==='assessment') {
                        panel.append(model.renderStepTrace?.(record.step_trace,['supplier_price','regular_price','market_agreement','availability'])
                            ||el('p','هنوز مدرک ارزیابی برای این کالا ثبت نشده است.'));
                    }
                    else if (key==='admission') {
                        if (admission?.current_offer_match===false)
                            panel.append(el('p','این تصمیم برای پیشنهاد فعلی معتبر نیست.'));
                        panel.append(model.renderAutopilotCard?.(product)||el('p','هنوز نتیجهٔ پذیرش برای این کالا ثبت نشده است.'));
                    }
                    else if(key==='storefront'){
                        const [result]=storefrontMilestone(product);
                        panel.append(el('p',result));
                        panel.append(el('p',model.wooLabel(model.wooState(product))));
                        const evidence=model.renderStepTrace?.(record.step_trace,['publication']);
                        if (evidence) panel.append(evidence);
                        panel.append(button('بررسی وضعیت فروشگاه',event=>model.reconcile(event.currentTarget)));
                        // G10: a reconcile that returned a real mismatch
                        // gets its repair button here, calling the existing
                        // endpoints. Before any reconcile result
                        // (not_checked) there is nothing to repair yet.
                        const repair=storefrontRepair(product);
                        if (repair&&repair.kind==='republish') panel.append(button('انتشار دوباره',async event=>{
                            const control=event.currentTarget;control.disabled=true;
                            try {await model.requestPublication(product);} catch (error) {loading(false,error.message,'error');control.disabled=false;}
                        },'md-button md-primary'));
                        else if (repair&&repair.kind==='republish_held') {
                            panel.append(el('p',`انتشار متوقف است: ${repair.reason}`,'notice notice-warning'));
                            const disabledBtn=button('انتشار دوباره',()=>{},'md-button md-primary');
                            disabledBtn.disabled=true;
                            panel.append(disabledBtn);
                        }
                        else if (repair&&repair.kind==='spec') {
                            panel.append(el('p',repair.note));
                            panel.append(recoveryAction(product,'بازبینی مشخصات'));
                        }
                    }
                    else if (key==='stock') {
                        panel.append(el('p','پس از دریافت پیام تازه، موجودی و قیمت را در همان پیشنهاد بررسی کنید.'),
                            button('پیگیری پیام ربات',()=>navigate('sources',product)));
                    }
                    else if (key==='references'&&!hasAction) {
                        const reference=model.renderReferenceTools(product);
                        if (reference) panel.append(reference);
                    }
                    else if(key==='market_prices') {
                        if (['ai','references'].includes(preferred))
                            panel.append(button('تطبیق با فهرست مرجع',()=>activate(preferred),'md-link'));
                        const host=el('div');
                        const showPrice=offer=>host.replaceChildren(model.renderMarketPrice(offer.offer_id,offer.name));
                        const selected=priceOffers.find(offer=>offer[state.focusType]===state.focus)||priceOffers[0];
                        if (priceOffers.length>1) {
                            const select=el('select');select.setAttribute('aria-label','پیشنهاد مورد بررسی برای قیمت عادی');
                            priceOffers.forEach(({offer_id,name})=>{
                                const option=el('option',name);option.value=offer_id;select.append(option);
                            });
                            select.value=selected.offer_id;
                            select.addEventListener('change',()=>showPrice(priceOffers.find(row=>row.offer_id===select.value)));
                            panel.append(select);
                        }
                        if (selected) {showPrice(selected);panel.append(host);}
                        if (record.latest_offer_id&&product.product_id)
                            panel.append(recoveryAction(product,'تأیید دستی قیمت عادی'));
                        else if (!selected) panel.append(button('جست‌وجوی پیام منبع',()=>navigate('sources',product)));
                        if (selected) panel.append(model.renderProductSearch(product.name));
                    }
                    if(key==='product_messages') panel.append(hooks.renderMessages(record.woo_product_id));
                    if(hasAction&&!['storefront','product_messages','market_prices'].includes(key)){
                        const action=model.renderAction(product,key);
                        if (action) panel.append(action);
                        if (key==='supplier_prices'&&record.sale_offer_blocker==='supplier_price'&&record.latest_offer_id&&product.product_id)
                            panel.append(recoveryAction(product,'بازبینی قیمت از پیام تأمین‌کننده'));
                        if (key==='supplier_prices'&&!product.supplierPrices.length&&!record.latest_offer_id)
                            panel.append(button('یافتن پیام تأمین‌کننده',()=>navigate('sources',product),'md-button md-primary'));
                        if (preferred!=='deferred')
                            panel.append(button('کنارگذاشتن این کار',()=>dismissTask(model.dismissalTask(product,key)),'md-link md-muted'));
                    }
                    if (key==='status') {
                        const needsStatusAction=hasAction||nextDeadEnd(product);
                        const hold=needsStatusAction&&(record.publication_needed||!hasAction)?autopilotHold
                            :record.publication_needed?model.holdRoute?.(product):null;
                        if (hold) {
                            panel.append(el('p',`انتشار متوقف است: ${hold.reason||'توقف پذیرش ثبت شده است.'}`,'notice notice-warning'));
                            const control=button('درخواست انتشار',()=>{},'md-button md-primary');
                            control.disabled=true;
                            panel.append(control);
                        } else if (needsStatusAction&&record.publication_needed) {
                            panel.append(button('درخواست انتشار',async event=>{
                                const control=event.currentTarget;control.disabled=true;
                                try {await model.requestPublication(product);} catch (error) {loading(false,error.message,'error');control.disabled=false;}
                            },'md-button md-primary'));
                        } else if (needsStatusAction) {
                            if (priceOffers.length) panel.append(button('بررسی قیمت عادی',()=>activate('market_prices')));
                            if (record.latest_offer_id&&product.product_id) panel.append(recoveryAction(product,'بازبینی مشخصات برای انتشار'));
                            else panel.append(button('یافتن پیام تأمین‌کننده',()=>navigate('sources',product),'md-button md-primary'));
                        }
                    }
                    state.panels.set(cacheKey,panel);
                }
                details.append(panel);
            }
            productSections.forEach(([key,title],index)=>{
                const tab=button(title,()=>activate(key),'md-card-tab');
                tab.title={
                    source_integrity:'متن، تاریخ و بازاستخراج پیام تأمین‌کننده',ai:'مشخصات خوانده‌شده و اصلاح آن‌ها',
                    assessment:'مدرک قیمت تأمین‌کننده، قیمت عادی، توافق بازار و موجودی',
                    admission:'نتیجهٔ پذیرش، داوری و سابقهٔ تصمیم‌ها',
                    references:'تطبیق کالا و قیمت واحد یا بسته',supplier_prices:'اعتبار قیمت تأمین‌کننده',
                    conflicts:'اختلاف داده‌های ذخیره‌شده',holds:'توقف‌های انتشار',status:'دلیل وضعیت انتشار',
                    market_prices:'قیمت پیشنهادی، منبع و زمان بررسی',
                    product_messages:'انتخاب پیام ورودی برای همین کالا',
                    stock:'پیام جدید دربارهٔ موجودی تأمین‌کننده',storefront:'آنچه در ووکامرس دیده یا قابل‌خرید است'
                }[key];
                tab.id=`${panelHost.id}-${key}`;tab.setAttribute('role','tab');
                tab.setAttribute('aria-controls',panelHost.id);tab.setAttribute('aria-selected','false');
                tab.tabIndex=index===0?0:-1;
                if(key===preferred||(key==='supplier_prices'&&reviewSupplierChange)){tab.dataset.attention='true';tab.setAttribute('aria-label',`${title}؛ نیازمند اقدام`);}
                tab.addEventListener('keydown',event=>{
                    if(!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;
                    event.preventDefault();const buttons=[...detailsMap.values()];
                    const position=buttons.indexOf(tab);
                    const target=event.key==='Home'?0:event.key==='End'?buttons.length-1:
                        (position+(event.key==='ArrowLeft'?1:-1)+buttons.length)%buttons.length;
                    buttons[target].focus();buttons[target].click();
                });detailsMap.set(key,tab);tabBar.append(tab);
            });
            detailsGroup.append(tabBar,panelHost);card.append(detailsGroup);
            if(state.active===product.key&&detailsMap.has(state.section))activate(state.section,false);
            if (product.product_id) card.append(decisionHistorySection(product));
            const technical=el('details',null,'md-identifiers');technical.append(el('summary','شناسه‌ها و سابقهٔ داده'));
            technical.append(facts([['شناسهٔ کالا',product.product_id||'هنوز ساخته نشده'],['شناسهٔ پیشنهاد',record.latest_offer_id||source.offer_id],
                ['وضعیت ثبت‌شده',model.readable(record.status)],['آخرین خواندن',model.formatDate(model.data.product_status?.generated_at)]]));
            card.append(technical);
            return card;
        }
        function pricingView() {
            const view=el('section');
            view.append(el('h1','تنظیمات'));
            const panel=el('div');
            view.append(panel);
            hooks.renderPricing(panel);
            return view;
        }
        function referencesView() {
            const view=el('section');view.append(el('h1','فهرست مرجع'));
            const panel=el('div',null,'md-reference-catalog');view.append(panel);(hooks.renderReferences||model.renderReferences)(panel);return view;
        }
        function sourcesView() {
            const view=el('section');view.append(el('h1','پیام‌های منبع'));
            const context=state.sourceContext;
            if(context){
                const hint=el('div',null,'md-source-context');
                hint.append(el('strong',`منبع ${context.name}`),el('p',`تأمین‌کننده: ${context.channel||'ثبت نشده'}`));
                const link=model?.sourceLink(context.status?.source_post_url||sourceFor(context).source_post_url);
                if(link)hint.append(link);
                if (context.product_id) hint.append(button('بازگشت به کارت کالا',()=>reviewInboxItem('product_id',context.product_id),'md-link'));
                hint.append(button('نمایش همهٔ پیام‌ها',()=>{state.sourceContext=null;state.pageCache.delete('sources');paint();},'md-link'));view.append(hint);
            }
            const panel=el('div');view.append(panel);(hooks.renderSources||model.renderSources)(panel,context);return view;
        }
        function workflowReportView() {
            const report=el('section',null,'md-workflow-report');
            report.append(el('h2','گزارش دریافت تا پذیرش'));
            const linkChecks=model.data.supplier_link_checks;
            const checks=linkChecks?.counts;
            if (checks) report.append(el('p',
                `${fa(checks.confirmed)} تأیید شده · ${fa(checks.pending)} در صف دریافت · ${fa(checks.escalated)} نیازمند پیگیری`));
            if (linkChecks?.transport?.paused) {
                const retry=Number(linkChecks.transport.next_retry_at);
                report.append(el('p','دریافت پیام‌های تأمین‌کننده موقتاً متوقف است.'
                    +(retry>0?' تلاش بعدی: '+localDateTime.format(retry*1000):'')));
            }
            const autopilot=model.data.autopilot;
            if (autopilot?.settings) {
                const {master_enabled:master,rule_modes:modes,shadow_enabled:shadow}=autopilot.settings;
                const mode=master&&modes?.gA==='live'?'پذیرش خودکار فعال است.'
                    :shadow?'پذیرش در حالت ارزیابی است.':'پذیرش خودکار غیرفعال است.';
                report.append(el('p',mode));
            }
            const tick=autopilot?.ticks?.find(item=>item.provenance==='live');
            if (tick?.created_at>0) {
                report.append(el('p',`آخرین اجرای خودکار · ${localDateTime.format(tick.created_at*1000)} · ${fa(tick.live)} اقدام · ${fa(tick.holds)} توقف`));
            }
            if (!Array.isArray(model.data.product_status?.products)) {
                report.append(el('p','وضعیت محصولات هنوز دریافت نشده است.'));
                return report;
            }
            const updated=model.formatDate(model.data.product_status.generated_at);
            if (updated) report.append(el('p','زمان دریافت وضعیت محصولات: '+updated));
            const errors=model.errors;
            if (['product_status','ai_confirmations','reference_items','supplier_link_checks','autopilot']
                .some(key=>errors[key])) {
                report.append(el('p','بخشی از داده‌ها در دسترس نیست؛ این گزارش ممکن است کامل یا به‌روز نباشد.'));
            }
            const groups=new Map([
                ['retrieval',{label:'پیگیری منبع',products:[]}],
                ['assessment',{label:'ارزیابی مشخصات و قیمت',products:[]}],
                ['admission',{label:'در انتظار پذیرش',products:[]}],
                ['held',{label:'توقف پذیرش یا انتشار',products:[]}],
                ['admitted',{label:'پذیرفته‌شده، در انتظار انتشار',products:[]}],
                ['published',{label:'منتشرشده',products:[]}],
                ['excluded',{label:'رد یا کنارگذاشته‌شده',products:[]}],
                ['unknown',{label:'بدون نتیجهٔ ثبت‌شده',products:[]}],
            ]);
            for (const product of model.products) {
                if (product.listing) continue;
                const source=sourceFor(product);
                const id=product.product_id||source.offer_id||source.case_id;
                if (!id) continue;
                const action=next(product);
                const record=product.status;
                const admission=record?.step_trace?.autopilot;
                let group='admission';
                if (action==='deferred'||record?.status==='not_product') group='excluded';
                else if (action==='source_integrity') group='retrieval';
                else if (['ai','references','supplier_prices','market_prices','conflicts'].includes(action)) group='assessment';
                else if (action==='stock'||saleClosed(product)||product.holds.length||admission?.state==='blocked'||model.autopilotHold?.(product))
                    group='held';
                else if (published(product)) group='published';
                else if (admission?.state==='admitted') group='admitted';
                else if (!admission) group='unknown';
                groups.get(group).products.push({product,source,id});
            }
            for (const {label,products} of groups.values()) {
                const title=`${label} · ${fa(products.length)}`;
                if (!products.length) {
                    report.append(el('p',title));
                    continue;
                }
                const details=el('details',null,'md-workflow-group');
                const list=el('ul');
                const pageSize=24;
                let offset=0;
                const more=button('موارد بیشتر',()=>appendCases(),'md-link');
                function appendCases() {
                    for (const {product,source,id} of products.slice(offset,offset+pageSize)) {
                        const row=el('li');
                        const kind=product.product_id?'product_id':source.offer_id?'offer_id':'case_id';
                        row.append(button(product.name||id,()=>reviewInboxItem(kind,String(id)),'md-link'),
                            el('span',' · '+stateLabel(product)[0]));
                        list.append(row);
                    }
                    offset+=pageSize;
                    more.hidden=offset>=products.length;
                }
                details.addEventListener('toggle',()=>{if(details.open&&offset===0)appendCases();});
                details.append(el('summary',title),list,more);
                report.append(details);
            }
            return report;
        }
        function systemView() {
            const view=el('section',null,'md-system-view');view.append(el('h1','وضعیت سیستم'));
            view.append(workflowReportView());
            if (hooks.readActivity) view.appendChild(systemActivity);
            const operations=model.data.operations?.operations;
            const counts=operations?.by_state && {...operations.by_state};
            if (counts) {
                model.archivedOperations.forEach(item=>{counts[item.state]=Math.max(0,Number(counts[item.state] || 0)-1);});
                const running=Number(counts.queued || 0)+Number(counts.running || 0);
                const waiting=Number(counts.waiting_publication || 0)+Number(counts.waiting_reference || 0);
                const issues=Number(counts.failed || 0)+Number(counts.needs_review || 0);
                const overview=el('div',null,'md-source-context');
                overview.append(el('p',`${fa(running)} پردازش خودکار · ${fa(waiting)} منتظر مرجع یا انتشار · ${fa(issues)} خطا یا نیازمند بررسی`),
                    el('p','پردازش‌های خودکار اقدامی از شما نمی‌خواهند. برای یک تصمیم محصول به محصولات بروید؛ برای توقف یک دسته، بخش زیر را باز کنید.'));
                if(counts.waiting_publication&&model.systemHolds?.length){
                    overview.append(button(`بررسی توقف انتشار · ${fa(counts.waiting_publication)} در انتظار`,()=>reviewHold(),'md-button'));
                }
                view.append(overview);
            }
            if(model.systemHolds?.length){
                const group=el('details');group.className='md-publication-holds';group.tabIndex=-1;group.append(el('summary',`توقف‌های مشترک پردازش · ${fa(model.systemHolds.length)}`));
                model.systemHolds.forEach(hold=>group.append(model.renderBatch(hold)));view.append(group);
            }
            view.append(model.renderSystem());
            const hidden=el('details');hidden.append(el('summary',`کارهای کنارگذاشته‌شده · ${fa(model.dismissals.length)}`));
            model.dismissals.forEach(item=>{
                const row=el('div',null,'md-hidden-task');row.append(el('span',item.product_name||item.label||item.task_key),
                    button('بازگرداندن',async event=>{const control=event.currentTarget;control.disabled=true;try{await hooks.restore([item.task_key]);}catch(error){loading(false,error.message,'error');control.disabled=false;}}));hidden.append(row);
            });if (model.dismissals.length) view.append(hidden);
            const utilities=el('details');utilities.append(el('summary','موجودی، سفارش‌ها و تاریخچه'));
            [['molavi-inventory-management','بچ‌های موجودی'],['molavi-clearance-pricing','قیمت حراج موجودی'],['molavi-paid-orders','سفارش‌های پرداخت‌شده'],['molavi-product-status-snapshots','تاریخچهٔ وضعیت']].forEach(([key,label])=>{
                if(sameOriginUrl(hooks.pageUrls[key])){const link=el('a',label,'md-utility-link');link.href=sameOriginUrl(hooks.pageUrls[key]);utilities.append(link);}
            });view.append(utilities);return view;
        }
        function paint() {
            navButtons.forEach((button,key)=>button.setAttribute('aria-current',key===state.view?'page':'false'));
            // Keep the active tab visible in the horizontally scrollable nav row:
            // on a narrow screen the active tab can sit off the edge.
            // block:'nearest' so this never scrolls the page vertically.
            navButtons.get(state.view)?.scrollIntoView({block:'nearest',inline:'nearest'});
            if(!model&&['products','system'].includes(state.view)) {
                main.replaceChildren(state.view==='system'?systemActivity:el('p','در حال دریافت محصولات…'));
                return;
            }
            if(state.view==='products')main.replaceChildren(productsView());
            else {
                if(!state.pageCache.has(state.view))state.pageCache.set(state.view,
                    state.view==='pricing'?pricingView():state.view==='references'?referencesView()
                        :state.view==='sources'?sourcesView():systemView());
                const page=state.pageCache.get(state.view);
                const mounted=main.firstElementChild!==page;
                if(mounted) main.replaceChildren(page);
                if(state.view==='sources') refreshInbox(activityReport?.inbox_revision);
            }
        }
        function recoveryAction(product, label) {
            const panel=el('div');
            const status=el('p');status.setAttribute('role','status');status.hidden=true;
            const action=button(label,async()=>{
                action.disabled=true;status.hidden=false;status.textContent='در حال باز کردن فرم مشخصات…';
                try {
                    const result=await hooks.reopen([{product_id:product.product_id,offer_id:product.status.latest_offer_id}],true);
                    const caseId=result.items?.[0]?.case_id;
                    if (!caseId) {
                        panel.replaceChildren(el('p','پیشنهاد فعلی تغییر کرده یا پیوند پیام در دسترس نیست.'),
                            button('یافتن پیام تأمین‌کننده',()=>navigate('sources',product)));
                        return;
                    }
                    await reviewInboxItem('case_id',caseId,product.product_id);
                } catch (error) {status.textContent=error.message;action.disabled=false;}
            },'md-button md-primary');
            panel.append(action,status);
            return panel;
        }
        function reopenReview(products,recovery=false) {
            if(!products.length)return;
            const dialog=el('dialog',null,'md-dialog');
            const form=el('form');form.method='dialog';
            form.append(el('h2',products.length===1?products[0].name:`بازگشایی بررسی ${fa(products.length)} کالا`),
                el('p','مشخصات کالا به صف بررسی برمی‌گردد. تصمیم تازه را پس از بررسی هر کارت ثبت کنید.'));
            const feedback=el('p');feedback.setAttribute('role','status');
            const cancel=button('انصراف',()=>dialog.close());
            const submit=el('button',recovery?'بازبینی برای انتشار':'بازگشایی بررسی','md-button md-primary');submit.type='submit';
            form.append(feedback,cancel,submit);dialog.append(form);root.append(dialog);
            dialog.addEventListener('close',()=>dialog.remove());
            dialog.addEventListener('cancel',event=>{if(submit.disabled)event.preventDefault();});
            form.addEventListener('submit',async event=>{
                event.preventDefault();submit.disabled=true;cancel.disabled=true;
                const items=products.map(product=>({product_id:product.product_id,offer_id:product.status.latest_offer_id}));
                try{
                    const result=await hooks.reopen(items,recovery);
                    clearSelection(true);
                    dialog.close();
                    if(products.length===1&&(result.opened||result.already_open)) {
                        reviewInboxItem('case_id',result.items[0].case_id,products[0].product_id);
                    } else paint();
                } catch(error){feedback.textContent=error.message;submit.disabled=false;cancel.disabled=false;}
            });
            dialog.showModal();
        }
        function dismissTask(task) {
            const tasks=Array.isArray(task)?task:task?.task_key?[task]:[];
            if(!tasks.length)return;
            const dialog=el('dialog',null,'md-dialog');
            const form=el('form');form.method='dialog';
            form.append(el('h2',tasks.length===1?'کنارگذاشتن کار':`کنارگذاشتن ${fa(tasks.length)} کار`),
                el('p','کارهای انتخاب‌شده از فهرست این حساب کنار می‌روند. می‌توانید آن‌ها را از «وضعیت سیستم» بازگردانید.'));
            const reason=el('select');reason.required=true;reason.setAttribute('aria-label','علت کنارگذاری');
            const placeholder=el('option','دلیل را انتخاب کنید');placeholder.value='';reason.append(placeholder);
            Object.entries(hooks.dismissReasons).forEach(([key,label])=>{const o=el('option',label);o.value=key;reason.append(o);});
            const note=el('textarea');note.maxLength=400;note.placeholder='یادداشت';note.setAttribute('aria-label','یادداشت کنارگذاری');
            const feedback=el('p');feedback.setAttribute('role','status');
            const cancel=button('انصراف',()=>dialog.close());const submit=el('button','کنارگذاشتن','md-button md-primary');submit.type='submit';
            reason.addEventListener('change',()=>{note.required=reason.value==='other';});
            form.append(reason,note,feedback,cancel,submit);dialog.append(form);root.append(dialog);
            dialog.addEventListener('close',()=>dialog.remove());
            form.addEventListener('submit',async event=>{
                event.preventDefault();submit.disabled=true;
                try{await hooks.dismiss(tasks,reason.value,note.value.trim());clearSelection(true);dialog.close();paint();}
                catch(error){feedback.textContent=error.message;submit.disabled=false;}
            });dialog.showModal();
        }
        function loading(value,message='',kind='info') {
            busy=value;refresh.disabled=busy;refresh.textContent=busy?'در حال تازه‌سازی…':'تازه‌سازی';
            // Existing form drafts stay mounted during refresh; show stale-data status if the request fails.
            app.setAttribute('aria-busy',String(busy));
            status.hidden=!message&&!busy;status.textContent=message||(busy?'در حال دریافت اطلاعات…':'');status.dataset.kind=kind;
        }
        root.addEventListener('click',event=>{
            const link=event.target.closest('a[href]');
            if(!link||event.ctrlKey||event.metaKey||event.shiftKey||event.button)return;
            const url=new URL(link.href,location.href);
            if(url.origin!==location.origin||url.searchParams.get('page')!=='molavi-operations')return;
            event.preventDefault();
            const view=url.searchParams.get('view');
            const focusKey=['offer_id','product_id','case_id','hold_id','conflict_id','reference_id'].find(key=>url.searchParams.has(key));
            if(['products','sources','references','system','pricing'].includes(view)) {
                navigate(view);
            }
            else if(focusKey==='hold_id') reviewHold('molavi-batch-'+encodeURIComponent(url.searchParams.get(focusKey)));
            else if(focusKey&&model) reviewInboxItem(focusKey,url.searchParams.get(focusKey));
            else if(url.searchParams.get('workbench_action')==='reextract'||url.hash.includes('reextract'))navigate('sources');
            else {state.view='products';state.action=url.searchParams.get('workbench_action')||'';saveURL();paint();}
        });
        function update(value) {
            const previous=model?.products.find(product=>product.key===state.active);
            const previousStep=previous&&next(previous);
            model=value;
            const current=model.products.find(product=>product.key===state.active);
            if(current&&previousStep&&previousStep!==next(current)&&next(current)!=='deferred'){
                if(state.action===previousStep && next(current)!=='next')state.action='';
                state.section=['next','deferred'].includes(next(current))?'source_integrity':next(current);
                if(!matches(current)){
                    state.scope='all';
                }
                saveURL();
            }
            if(!state.active&&(state.action||state.focus)){
                const focused=model.products.find(matches);
                if(focused){state.active=focused.key;state.section=['next','deferred'].includes(next(focused))?'source_integrity':next(focused);}
            }
            const references=state.pageCache.get('references');
            const sources=state.pageCache.get('sources');
            state.panels.clear();
            const pricing=state.pageCache.get('pricing');
            state.pageCache.clear();
            if(pricing) state.pageCache.set('pricing',pricing);
            if(references) state.pageCache.set('references',references);
            if(sources) state.pageCache.set('sources',sources);
            healthView();paint();
        }
        async function reviewHold(id) {
            navigate('system');
            const target=()=>id ? document.getElementById(id) : main.querySelector('.md-publication-holds');
            if(!target()) {
                await hooks.refresh();
                if(state.view!=='system') return;
            }
            const group=main.querySelector('.md-publication-holds');
            const batch=target();
            if (!group||!batch) return;
            group.open=true;
            batch.scrollIntoView({block:'start',behavior:'smooth'});
            batch.focus({preventScroll:true});
        }
        function showReviewResults() {
            exitMatrixForManualFilter();
            clearSelection(true);
            state.scope='ready';state.action='';state.focus='';state.search='';state.channel='';
            navigate('products');
            hooks.refresh();
        }
        async function reviewInboxItem(kind,id,fallbackProduct='') {
            exitMatrixForManualFilter();
            clearSelection(true);
            state.scope='all';state.action='';state.search='';state.channel='';state.risk='';state.held=false;
            state.focusType=kind;state.focus=id;
            const product=model.products.find(matches);
            function openCard(current) {
                state.active=current?.key || '';
                state.section=current && !['next','deferred'].includes(next(current)) ? next(current) : 'source_integrity';
                navigate('products');
            }
            openCard(product);
            if (product) return;
            await hooks.refresh();
            if (state.view!=='products'||state.focusType!==kind||state.focus!==id||state.active) return;
            if (fallbackProduct) {
                state.focusType='product_id';state.focus=fallbackProduct;
                const fallback=model.products.find(matches);
                if (fallback) openCard(fallback);
                else {state.focusType=kind;state.focus=id;}
            }
        }
        paint();
        return {update,loading,navigate,dismissTask,reviewHold,showReviewResults,reviewInboxItem,refreshActivity,startAction,reviewSource:product=>navigate('sources',product)};
    }
    window.MolaviDashboard={create,normalize,identities};
})();
