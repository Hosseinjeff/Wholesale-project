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
    const normalize = value => String(value || '').normalize('NFKC').toLocaleLowerCase('fa')
        .replace(/[يى]/g,'ی').replace(/ك/g,'ک').replace(/[۰-۹]/g,c=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(c))
        .replace(/[٠-٩]/g,c=>'٠١٢٣٤٥٦٧٨٩'.indexOf(c)).replace(/[\s\u200c]+/g,' ').trim();
    const sections = [
        ['source_integrity','پیام تأمین‌کننده'],['ai','مشخصات'],['references','مرجع'],['product_messages','پیام‌های کالا'],
        ['supplier_prices','قیمت تأمین‌کننده'],['market_prices','قیمت عادی'],['conflicts','همگام‌سازی'],['holds','انتشار'],['stock','موجودی'],['storefront','فروشگاه']
    ];
    const actionLabels = {source_integrity:'بررسی منبع',ai:'بررسی مشخصات',references:'انتخاب مرجع',product_messages:'پیام‌های کالا',
        supplier_prices:'تأیید قیمت',market_prices:'بررسی قیمت عادی',conflicts:'رفع تعارض',holds:'بررسی توقف',status:'بررسی انتشار',stock:'پیگیری موجودی',storefront:'بررسی فروشگاه'};
    const sourceFor = product => product.ai[0] || product.supplierPrices[0] || product.references[0] || {};
    function identities(product) {
        return [product.product_id,product.status?.latest_offer_id,product.status?.reference_match_id,
            ...product.ai.flatMap(row=>[row.case_id,row.offer_id,...(row.reference_candidates || []).map(c=>c.reference_id)]),
            ...product.references.flatMap(row=>[row.case_id,row.offer_id,...(row.candidates || []).map(c=>c.reference_id)]),
            ...product.conflicts.map(row=>row.conflict_id),...product.holds.map(row=>row.hold_id),
            ...product.supplierPrices.flatMap(row=>[row.offer_id,row.product_id])].filter(Boolean).map(String);
    }
    // Streamline funnel («مسیر انتشار», owner request 2026-11-26): the
    // aggregate view of the same 7 publication steps the per-card trace
    // («مراحل انتشار این کالا») shows. Every count below is computed from
    // product.status.step_trace — the same evaluation the card renders — so
    // the funnel and the card trace can never disagree. A product is stuck
    // at the FIRST step (in pipeline order) that blocks it; a product with
    // no blocking step is flowing (or published, when the publication step
    // is ok). 'warn'/'info' do not block by themselves — only the states
    // that actually stop publication do (see streamlineStepBlocks).
    const STREAMLINE_STEPS=[
        {key:'supplier_price',label:'قیمت تأمین‌کننده',action:'تأیید قیمت تأمین‌کننده'},
        {key:'regular_price',label:'قیمت عادی',action:'بررسی قیمت عادی'},
        {key:'market_agreement',label:'توافق بازار',action:'بررسی نقل‌قول‌های بازار'},
        {key:'availability',label:'موجودی',action:'پیگیری موجودی'},
        {key:'admission',label:'پذیرش خودکار (gA)',action:'بررسی توقف پذیرش'},
        {key:'verdict',label:'داوری',action:'بازبینی داوری'},
        {key:'publication',label:'انتشار / فروشگاه',action:'بررسی انتشار'},
    ];
    const STREAMLINE_REASONS={
        supplier_price:{missing_price:'قیمت ثبت نشده',no_source_url:'پیام منبع ثبت نشده',
            awaiting_confirm:'در انتظار تأیید مالک',uncheckable:'لینک منبع خوانده نشد',
            stale:'قیمت کهنه (بیش از ۱۴ روز)',never_verified:'قیمت هرگز تأیید نشده'},
        regular_price:{missing:'قیمت عادی ثبت نشده',expired:'قیمت عادی منقضی شده',
            unverified:'قیمت عادی تأیید نشده',no_spread:'قیمت فروش از قیمت عادی بیشتر است',
            thin_spread:'اختلاف قیمت برای تخفیف کافی نیست'},
        market_agreement:{disagree:'نقل‌قول‌های بازار همخوان نیستند'},
        availability:{out_of_stock:'تأمین‌کننده ناموجود اعلام کرده'},
        admission:{owner_hold:'توقف به دستور مالک',verdict_hold:'توقف به‌خاطر داوری پرچم‌خورده',other_hold:'توقف پذیرش'},
        verdict:{flag:'داوری پرچم خورد'},
        publication:{awaiting_publish:'آمادهٔ انتشار؛ هنوز منتشر نشده',sale_closed:'منتشر شده، فروش بسته',sale_block:'فروش متوقف است'},
    };
    function streamlineStep(trace,key) {
        const steps=trace?.steps;
        if(!Array.isArray(steps))return null;
        return steps.find(item=>item.key===key)||null;
    }
    function streamlineStepFact(step,label) {
        if(!step||!Array.isArray(step.facts))return undefined;
        const fact=step.facts.find(item=>item[0]===label);
        return fact?fact[1]:undefined;
    }
    // Whether this trace step actually stops publication. 'bad' always
    // blocks. The supplier step is the exception that proves the rule: a
    // price that was never verified has trace status 'warn' (the trace's
    // default for state needs_review), but the sale-offer blocker
    // 'supplier_price' is set for exactly that state — so the blocker is
    // the discriminator there, and a 7–14 day 'warning' (still usable, no
    // blocker) does not block. 'warn' blocks only where the warning IS the
    // block: an unverified regular price (the sale offer needs a current
    // one), a disagreeing market (the market hold), and a draft /
    // sale-closed storefront (the publish itself is the remaining work). A
    // pending verdict does not stop anything — that 'warn' never blocks.
    // The spread blockers (no_spread/thin_spread) live on the regular-price
    // step even when the regular price itself is current, so the blocker
    // counts there. A not-yet-built storefront blocks only once the
    // admission has been evaluated and passed — before that the product is
    // still flowing toward its first evaluation, not stuck at publication.
    function streamlineStepBlocks(product,step) {
        if(!step)return false;
        const key=step.key;
        if(key==='supplier_price')return step.status==='bad'||product.status?.sale_offer_blocker==='supplier_price';
        if(key==='regular_price')return step.status==='bad'||step.status==='warn'
            ||['no_spread','thin_spread'].includes(product.status?.sale_offer_blocker);
        if(key==='market_agreement')return step.status==='warn'&&step.status_label==='ناهمخوان';
        if(key==='availability')return step.status==='bad';
        if(key==='admission')return step.status==='bad';
        if(key==='verdict')return step.status==='bad';
        if(key==='publication') {
            if(step.status==='warn'||step.status==='bad')return true;
            if(step.status!=='info')return false;
            const admission=streamlineStep(product.status?.step_trace,'admission');
            return admission&&admission.status==='ok';
        }
        return false;
    }
    // The step this product is stuck at: the first blocking step in
    // pipeline order, or '' when nothing blocks it. A product without a
    // trace cannot be placed — it is not stuck anywhere (see
    // streamlineFunnel's untraced count) rather than guessed at a step.
    // A published product has completed the pipeline, so it has no current
    // blocker step even when it carries a hold (the hold blocks
    // re-admission, and the card shows that — the funnel counts the
    // product as published, not stuck). This is what keeps the funnel's
    // counts and the Products list step filter in exact agreement: the
    // filter uses this same function, so a step's list can never show a
    // product the funnel does not count there.
    function streamlineStuckStep(product) {
        const trace=product.status?.step_trace;
        if(!trace||!Array.isArray(trace.steps))return '';
        const publication=streamlineStep(trace,'publication');
        if(publication&&publication.status==='ok')return '';
        for(const item of STREAMLINE_STEPS) {
            if(streamlineStepBlocks(product,streamlineStep(trace,item.key)))return item.key;
        }
        return '';
    }
    // Exactly one reason per stuck product, so the reasons for a step always
    // sum to the step's count (no product counted twice, none missing).
    // The reason is read from the same trace facts the card shows, plus the
    // sale-offer blocker and the autopilot hold — never invented.
    function streamlineStuckReason(product,hold) {
        const stuck=streamlineStuckStep(product);
        if(!stuck)return '';
        const trace=product.status?.step_trace;
        if(stuck==='supplier_price') {
            const step=streamlineStep(trace,'supplier_price');
            const sale=streamlineStepFact(step,'قیمت ثبت‌شده');
            if(step.status_label==='ثبت نشده'||(typeof sale==='number'&&sale<=0))return 'missing_price';
            const sourceUrl=product.status?.source_post_url||sourceFor(product)?.source_post_url||'';
            if(!sourceUrl)return 'no_source_url';
            const link=streamlineStepFact(step,'بررسی لینک');
            if(link==='بدون تغییر')return 'awaiting_confirm';
            if(link==='قابل بررسی نیست')return 'uncheckable';
            if(step.status_label==='کهنه')return 'stale';
            return 'never_verified';
        }
        if(stuck==='regular_price') {
            const blocker=product.status?.sale_offer_blocker;
            if(blocker==='no_spread')return 'no_spread';
            if(blocker==='thin_spread')return 'thin_spread';
            const step=streamlineStep(trace,'regular_price');
            if(step.status_label==='ثبت نشده')return 'missing';
            if(step.status_label==='منقضی شده')return 'expired';
            return 'unverified';
        }
        if(stuck==='market_agreement')return 'disagree';
        if(stuck==='availability')return 'out_of_stock';
        if(stuck==='admission') {
            if(hold&&hold.gate==='admission_owner')return 'owner_hold';
            const verdict=streamlineStep(trace,'verdict');
            if(verdict&&verdict.status==='bad')return 'verdict_hold';
            return 'other_hold';
        }
        if(stuck==='verdict')return 'flag';
        if(stuck==='publication') {
            const step=streamlineStep(trace,'publication');
            if(step.status_label==='منتشر شده، فروش بسته')return 'sale_closed';
            if(step.status==='bad')return 'sale_block';
            return 'awaiting_publish';
        }
        return '';
    }
    // The funnel aggregate for a product list: per-step stuck counts with
    // their reason breakdowns, plus the totals the summary line needs.
    // holdFor resolves the autopilot hold for a product (model.autopilotHold
    // in the dashboard; a stub in tests). Products without a trace are
    // counted as untraced, never assigned to a step.
    function streamlineFunnel(products,holdFor) {
        const steps=STREAMLINE_STEPS.map(item=>({...item,count:0,reasons:[]}));
        const byKey=new Map(steps.map(item=>[item.key,item]));
        const reasonCounts=new Map();
        let published=0,flowing=0,untraced=0;
        for(const product of products) {
            const trace=product.status?.step_trace;
            if(!trace||!Array.isArray(trace.steps)){untraced++;continue;}
            const publication=streamlineStep(trace,'publication');
            if(publication&&publication.status==='ok'){published++;continue;}
            const stuck=streamlineStuckStep(product);
            if(!stuck){flowing++;continue;}
            const entry=byKey.get(stuck);
            entry.count++;
            const reason=streamlineStuckReason(product,holdFor?holdFor(product):null);
            const key=stuck+'|'+reason;
            reasonCounts.set(key,(reasonCounts.get(key)||0)+1);
        }
        for(const entry of steps) {
            const rows=[];
            for(const [key,count] of reasonCounts) {
                const [stepKey,reasonKey]=key.split('|');
                if(stepKey!==entry.key)continue;
                rows.push({key:reasonKey,label:STREAMLINE_REASONS[entry.key]?.[reasonKey]||reasonKey,count});
            }
            rows.sort((a,b)=>b.count-a.count);
            entry.reasons=rows.slice(0,3);
        }
        let bottleneck='';
        for(const entry of steps) {
            if(entry.count>0&&(!bottleneck||entry.count>byKey.get(bottleneck).count))bottleneck=entry.key;
        }
        const topReason=bottleneck?byKey.get(bottleneck).reasons[0]||null:null;
        return {total:products.length,published,flowing,untraced,steps,bottleneck,topReason};
    }
    function create(root, hooks) {
        const params = new URLSearchParams(location.search);
        const focusType=['product_id','offer_id','case_id','conflict_id','hold_id','reference_id'].find(key=>params.get(key)) || 'product_id';
        const state = {
            focusType,
            view:['products','references','sources','system','pricing','streamline'].includes(params.get('view')) ? params.get('view')
                : params.get('workbench_action') === 'reextract' || location.hash.includes('reextract') ? 'sources' : 'products',
            scope:params.get('scope') || 'ready',action:params.get('workbench_action') || '',
            focus:['product_id','offer_id','case_id','conflict_id','hold_id','reference_id'].map(key=>params.get(key)).find(Boolean) || '',
            search:params.get('q') || '',channel:params.get('channel') || '',limit:24,
            step:STREAMLINE_STEPS.some(item=>item.key===params.get('step')) ? params.get('step') : '',
            stepReason:params.get('step_reason') || '',
            risk:['red','amber','green','none'].includes(params.get('risk')) ? params.get('risk') : '',
            held:params.get('held')==='1',
            active:'',section:'',panels:new Map(),pageCache:new Map(),selecting:false,selected:new Set()
        };
        if (state.scope === 'attention') state.scope = 'ready';
        if (!Object.hasOwn(actionLabels,state.action)) state.action = '';
        if (state.focus) state.scope = 'all';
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
        [['products','محصولات'],['streamline','مسیر انتشار'],['references','فهرست مرجع'],['sources','پیام‌های منبع'],['system','وضعیت سیستم']].forEach(([key,label])=>{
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
        app.append(head,nav,activityBar,activityLive,status,health,main); root.replaceChildren(app);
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
                    if (item.automaticMarket) {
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
            const signature=JSON.stringify([groups,quota,activityStale,receipts]);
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
            const visible=rows.slice(0,2);
            top.append(...visible);
            const announcement=visible.map(row=>row.firstChild.textContent).join(' | ');
            if (activityLive.textContent!==announcement) activityLive.textContent=announcement;
            activityBar.replaceChildren(top);
            activityBar.hidden=!rows.length;
            if (rows.length>2) {
                const history=el('details',null,'md-activity-history');
                history.open=activityHistoryOpen;
                history.addEventListener('toggle',()=>{if(history.isConnected) activityHistoryOpen=history.open;});
                const list=el('ul',null,'md-activity-list');
                list.append(...rows.slice(2));
                history.append(el('summary',`فعالیت‌های دیگر (${fa(rows.length-2)})`),list);
                activityBar.append(history);
            }
            if (focusIndex>=0) activityBar.querySelectorAll('button')[focusIndex]?.focus({preventScroll:true});
            if (activityStale && groups.length) activityBar.appendChild(el('small','آخرین وضعیت دریافت‌شده'));
            if (!hooks.readActivity) return;
            all.append(...groups.map(entry=>groupRow(entry,quota)));
            const nextQuota=quotaView(quota);
            systemActivity.replaceChildren();
            if (groups.length) systemActivity.appendChild(all);
            systemActivity.appendChild(nextQuota);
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
                        label:failed?'بررسی قیمت عادی ناموفق بود':event.kind==='restored'?'منبع قیمت دوباره در دسترس است':'قیمت عادی به‌روز شد',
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
            ['view','scope','q','channel','workbench_action','product_id','offer_id','case_id','conflict_id','hold_id','reference_id','risk','held','step','step_reason'].forEach(key=>url.searchParams.delete(key));
            if(state.view!=='products')url.searchParams.set('view',state.view);
            if(state.scope!=='attention')url.searchParams.set('scope',state.scope);
            if(state.search)url.searchParams.set('q',state.search);
            if(state.channel)url.searchParams.set('channel',state.channel);
            if(state.action)url.searchParams.set('workbench_action',state.action);
            if(state.focus)url.searchParams.set(state.focusType,state.focus);
            if(state.risk)url.searchParams.set('risk',state.risk);
            if(state.held)url.searchParams.set('held','1');
            if(state.step)url.searchParams.set('step',state.step);
            if(state.step&&state.stepReason)url.searchParams.set('step_reason',state.stepReason);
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
        function stateLabel(product) {
            if(product.holds.length)return ['انتشار متوقف','blocked'];
            if(next(product)==='stock')return ['منتظر موجودی','unknown'];
            if(product.status?.status==='not_product'&&next(product)==='next')return ['رد شده','neutral'];
            if(priceBlocked(product)) {
                const blocker=product.status?.sale_offer_blocker;
                if(blocker==='no_spread')return ['قیمت عادی با قیمت تأمین‌کننده هم‌خوانی ندارد','unknown'];
                if(blocker==='thin_spread')return ['اختلاف قیمت برای تخفیف کافی نیست','unknown'];
                if(blocker==='supplier_price')return ['در انتظار قیمت تأمین‌کننده','unknown'];
                if(blocker==='regular_price')return ['در انتظار قیمت عادی','unknown'];
                return ['در انتظار قیمت','unknown'];
            }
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
            // Streamline step filter (the funnel's drill-in): the product
            // must be stuck at this step — the same stuck-step function the
            // funnel counts with, so the list and the funnel cannot disagree.
            if(state.step){
                if(streamlineStuckStep(product)!==state.step)return false;
                if(state.stepReason&&streamlineStuckReason(product,model&&model.autopilotHold?model.autopilotHold(product):null)!==state.stepReason)return false;
            }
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
                    clearSelection();state.scope=key;state.action='';state.focus='';state.step='';state.stepReason='';state.limit=24;saveURL();paint();
                },'md-scope');item.setAttribute('aria-pressed',String(state.scope===key&&(!state.action||key==='published')));scopeBar.append(item);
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
            risk.addEventListener('change',()=>{clearSelection();state.risk=risk.value;state.limit=24;saveURL();paintList();});
            const heldWrap=el('label',null,'md-filter-held');
            const heldBox=el('input');heldBox.type='checkbox';heldBox.checked=state.held;
            heldBox.setAttribute('aria-label','فقط کالاهای توقف‌دار');
            heldBox.addEventListener('change',()=>{clearSelection();state.held=heldBox.checked;state.limit=24;saveURL();paintList();});
            heldWrap.append(heldBox,document.createTextNode(' فقط توقف‌دار'));
            filters.append(search,action,channel,risk,heldWrap);view.append(filters);
            // Supplier link checks (round eight) and market agreement
            // (round nine): the owner's confirm list, changed prices, the
            // uncheckable report, and the market-agreement report sit above
            // the product list while the supplier-price queue is open.
            if (state.action==='supplier_prices'&&model.renderLinkChecks) view.append(model.renderLinkChecks());
            if (state.action==='supplier_prices'&&model.renderMarketAgreement) view.append(model.renderMarketAgreement());
            const focus=el('div',null,'md-active-filter');focus.hidden=!state.focus&&!state.step;
            if(state.focus)focus.append(el('span',`شناسه: ${state.focus}`),button('نمایش همه',()=>{clearSelection();state.focus='';saveURL();paint();},'md-link'));
            // Streamline step filter chip: the funnel's drill-in, with the
            // step (and reason, when set) named so the owner knows what the
            // list is showing — and a way back out.
            if(state.step){
                const stepDef=STREAMLINE_STEPS.find(item=>item.key===state.step);
                const reasonLabel=state.stepReason?STREAMLINE_REASONS[state.step]?.[state.stepReason]:'';
                focus.append(el('span',`مرحله: ${stepDef?stepDef.label:state.step}${reasonLabel?` — ${reasonLabel}`:''}`),
                    button('نمایش همه',()=>{clearSelection();state.step='';state.stepReason='';saveURL();paint();},'md-link'));
            }
            view.append(focus);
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
                list.querySelectorAll('.md-select-product').forEach(input=>{input.checked=state.selected.has(input.value);});
                paintSelection();
            },'md-link');
            const selectedProducts=()=>eligible.filter(product=>state.selected.has(product.key));
            const reopen=button('بازگشایی بررسی',()=>reopenReview(selectedProducts().filter(reopenable)));
            const dismiss=button('کنارگذاشتن کار',()=>dismissTask(selectedProducts().map(dismissal).filter(task=>task?.task_key)));
            selection.append(selectedCount,selectAll,reopen,dismiss);
            function paintSelection() {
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
            const more=button('نمایش بیشتر',()=>{state.limit+=24;paintList();},'md-button md-more');
            const paintList=()=>{
                const rows=candidates.filter(matches).sort((a,b)=>{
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
                count.textContent=`${fa(rows.length)} کالا`;
                list.replaceChildren();
                rows.slice(0,state.limit).forEach(product=>list.append(productCard(
                    product,state.selecting&&eligibleKeys.has(product.key)?paintSelection:null)));
                paintSelection();
                if(!rows.length&&state.focusType==='offer_id'&&state.focus&&hooks.readOfferHistory) {
                    showOfferHistory(list,state.focus);
                } else if(!rows.length) {
                    const readyScope = state.scope==='ready'&&!state.action&&!state.search&&!state.channel;
                    const emptyView=empty(readyScope
                        ? (Object.values(model.errors).some(Boolean) ? 'فهرست کارهای آماده کامل نیست' : 'کار آمادهٔ بررسی در این فهرست نیست')
                        : state.focusType==='offer_id'&&state.focus ? 'کارت قابل بررسی برای این پیشنهاد پیدا نشد.' : 'موردی در این فهرست نیست');
                    if(state.action&&!state.focus) {
                        emptyView.append(button('نمایش همهٔ کارها',()=>{clearSelection();state.action='';state.limit=24;saveURL();paint();},'md-button'));
                    }
                    if(state.step) {
                        emptyView.append(button('نمایش همهٔ کالاها',()=>{clearSelection();state.step='';state.stepReason='';state.limit=24;saveURL();paint();},'md-button'));
                    }
                    list.append(emptyView);
                }
                more.hidden=rows.length<=state.limit;
            };
            let searchTimer;
            search.addEventListener('input',()=>{
                clearSelection();paintSelection();list.querySelectorAll('.md-select-product').forEach(input=>{input.checked=false;input.disabled=true;});
                selectAll.disabled=true;
                state.search=search.value;state.limit=24;clearTimeout(searchTimer);
                searchTimer=setTimeout(()=>{selectAll.disabled=false;saveURL();paintList();},160);
            });
            action.addEventListener('change',()=>{clearSelection();state.action=action.value;state.step='';state.stepReason='';state.limit=24;saveURL();paintList();});
            channel.addEventListener('change',()=>{clearSelection();state.channel=channel.value;state.limit=24;saveURL();paintList();});
            view.append(controls,selection,list,more);paintList();return view;
        }
        function productCard(product,selectionChanged=null) {
            if(product.listing) {
                const card=el('article',null,'md-product-card');card.dataset.productKey=product.key;
                const header=el('header',null,'md-card-header md-unlinked-header');
                const identity=el('div',null,'md-product-identity');identity.append(el('h2',product.name));
                if(product.channel) identity.append(el('p',product.channel));
                header.append(identity,el('span',priceBlocked(product)?'قیمت تأییدنشده':'بدون پیوند بررسی','md-badge md-neutral'));
                if(product.listing.edit_url) {
                    const link=el('a','ویرایش در ووکامرس','md-link');
                    link.href=product.listing.edit_url;header.append(link);
                }
                card.append(header);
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
            const sourceImage=preferred==='ai'||!record.latest_offer_id ? source.image_file_id
                : record.image_file_id||(source.offer_id===record.latest_offer_id?source.image_file_id:null);
            const priceOffers=model.marketPriceOffers(product,preferred);
            const [label,tone]=stateLabel(product);
            const card=el('article',null,'md-product-card');card.dataset.productKey=product.key;
            const header=el('header',null,'md-card-header');
            const icon=el('span',(product.name||'ک').slice(0,1),'md-product-mark');icon.setAttribute('aria-hidden','true');
            const identity=el('div',null,'md-product-identity');identity.append(el('h2',product.name),el('p',product.channel||'تأمین‌کننده ثبت نشده'));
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
            header.append(model.renderSourceImage(sourceImage,icon),identity,el('span',label,`md-badge md-${tone}`));card.append(header);
            if(state.scope==='published'&&!state.selecting&&reopenable(product))
                card.append(button('بازگشایی بررسی',()=>reopenReview([product]),'md-link md-card-action'));
            // A failed confirm-publish leaves a note at the top of the product's
            // own card, on every tab: the action panel alone cannot carry it,
            // because a product whose current step is the regular-price tab
            // never renders through renderAction. The server only lists
            // products outside the published-review catalog, so a product that
            // went live despite its job failing gets no warning.
            const publishFailure = model.data.operations?.operations?.failed_publish_by_product?.[product.product_id];
            if (publishFailure) {
                const reason = model.publishFailureReason ? model.publishFailureReason(publishFailure.error) : String(publishFailure.error || '');
                card.append(el('div', `آخرین انتشار این کالا کامل نشد: ${reason}`, 'notice notice-warning'));
            }
            // An autopilot hold surfaces first in the list and on the card, so
            // the owner sees the exact reason before anything else.
            const autopilotHold = model.autopilotHold ? model.autopilotHold(product) : null;
            if (autopilotHold) {
                card.append(el('div', `نیازمند تصمیم: ${autopilotHold.reason}`, 'notice notice-warning'));
            }
            // Autopilot state on the card (owner request 2026-11-26): the
            // decisions tab dissolves into the Products cards, so the card
            // itself shows the state, the reason, the history and the
            // actions — on the first view, above the tabs.
            if (model.renderAutopilotCard) {
                const autopilotSection = model.renderAutopilotCard(product);
                if (autopilotSection) card.append(autopilotSection);
            }
            // G11: published but sale closed — say why on the first view,
            // with the matching button. An owner hold can be released from
            // here (the same release_hold the history row calls); a
            // flag-based block cannot be released (release_hold only
            // releases an owner hold, and the flag expires on its own), so
            // the storefront tab is the path — unless the next-step line
            // already offers it.
            if (saleClosed(product)) {
                const saleLine=el('div',null,'md-next-action');
                const closedReason=saleClosedReason(product);
                saleLine.append(el('p',closedReason?`مجوز فروش: ${closedReason}`:'فروش این کالا بسته است.'));
                const ownerHeldSale=model.data&&model.data.autopilot&&Array.isArray(model.data.autopilot.holds)
                    &&model.data.autopilot.holds.some(hold=>hold.gate==='admission_owner'&&String(hold.product_id)===String(product.product_id));
                if (ownerHeldSale) {
                    saleLine.append(button('رفع توقف پذیرش',async event=>{
                        const control=event.currentTarget;control.disabled=true;
                        try {await model.releaseAutopilotHold(product);} catch (error) {loading(false,error.message,'error');control.disabled=false;}
                    },'md-button md-primary'));
                } else if (preferred!=='storefront') {
                    saleLine.append(button('بررسی فروشگاه',()=>activate('storefront'),'md-button'));
                }
                card.append(saleLine);
            }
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
                if (keys.length) nextLine.append(button('بازگرداندن همین بررسی',async event=>{
                    const control=event.currentTarget;control.disabled=true;state.active=product.key;
                    try {await hooks.restore(keys);} catch (error) {loading(false,error.message,'error');control.disabled=false;}
                },needsPriceRegistration?'md-button':'md-button md-primary'));
                else nextLine.append(button('کارهای کنارگذاشته‌شده',()=>navigate('system'),'md-link'));
            }else if(nextDeadEnd(product)){
                // G4: the only state with literally no path — an unpublished
                // product matching no queue. Say so on the first view and
                // point at the status tab, where the reason can be checked;
                // when the gates look clear, offer the publish request
                // directly (the server is the final arbiter, as in the tab).
                nextLine.append(el('p','وضعیت این کالا روشن نیست — دلیل را بررسی کنید.'));
                nextLine.append(button('بررسی انتشار',()=>activate('status'),'md-button md-primary'));
                if (nextDeadEndPublishable(product)) nextLine.append(button('درخواست انتشار',async event=>{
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
            if (nextLine.childNodes.length) card.append(nextLine);
            const detailsGroup=el('div',null,'md-card-sections');
            const tabBar=el('div',null,'md-card-tabs');tabBar.setAttribute('role','tablist');
            tabBar.setAttribute('aria-label',`بخش‌های ${product.name}`);
            const panelHost=el('div',null,'md-card-panel');panelHost.setAttribute('role','tabpanel');
            panelHost.id=`md-panel-${++sequence}`;panelHost.hidden=true;
            const detailsMap=new Map();
            const currentSection=preferred==='status'?['status','انتشار']:sections.find(([key])=>key===preferred);
            const sourceSection=sections[0];
            const productSections=currentSection
                ? (currentSection===sourceSection?[sourceSection]:[currentSection,sourceSection])
                : preferred==='deferred'?[sourceSection]:[sourceSection,sections.at(-1)];
            if(record.woo_product_id&&preferred!=='product_messages') productSections.push(['product_messages','پیام‌های کالا']);
            if (preferred==='next'&&record.latest_offer_id&&!record.source_integrity_issues?.length&&record.status!=='not_product')
                productSections.push(['references','مرجع']);
            if(priceOffers.length&&preferred!=='market_prices') productSections.splice(currentSection?1:0,0,['market_prices','قیمت عادی']);
            // G3: a hold-routed product keeps its status tab, so the owner can
            // open it and see WHY publication is disabled (the disabled button
            // + the hold reason) instead of the tab silently vanishing when
            // the next step moves to the hold's cause. The tab is not the
            // preferred action, so its content renders through the hold
            // branch in fill() below, not the action block.
            if (model.holdRoute && model.holdRoute(product) && record.publication_needed) productSections.push(['status','انتشار']);
            // G4: a 'next' product's status tab must exist so the first-view
            // «بررسی انتشار» button can open it. Without it, activate('status')
            // finds no tab and the button does nothing.
            if (nextDeadEnd(product)&&!productSections.some(([key])=>key==='status')) productSections.push(['status','انتشار']);
            // G8: a thin-spread card offers «بررسی قیمت عادی» on the first
            // view, so the market tab must exist even when there is no
            // price offer to splice it in for (no latest offer yet).
            if (preferred==='status'&&record.sale_offer_blocker==='thin_spread'&&!productSections.some(([key])=>key==='market_prices')) productSections.push(['market_prices','قیمت عادی']);
            // G11: a sale-closed card offers «بررسی فروشگاه» on the first
            // view (unless the next step already points there), so the
            // storefront tab must exist for that button to open.
            if (saleClosed(product)&&!productSections.some(([key])=>key==='storefront')) productSections.push(['storefront','فروشگاه']);
            // G3 follow-up: a hold-routed product keeps its storefront tab
            // too. When the normal step was 'next', the tab bar fell back to
            // the storefront tab (sections.at(-1)); when it was 'storefront',
            // the tab was the preferred one. Routing the next step to the
            // hold's cause must not silently drop that tab — the owner can
            // still run the reconcile from it, and the tab is not the
            // preferred action, so it renders through the ordinary
            // storefront branch in fill() below.
            if (model.holdRoute && model.holdRoute(product) && record.woo_product_id) productSections.push(['storefront','فروشگاه']);
            function activate(key, scroll=true) {
                state.active=product.key;state.section=key;
                main.querySelectorAll('.md-card-panel').forEach(item=>{if(item!==panelHost)item.hidden=true;});
                main.querySelectorAll('.md-card-tab').forEach(item=>{
                    item.setAttribute('aria-selected','false');item.tabIndex=item.parentElement.firstElementChild===item?0:-1;
                });
                const tab=detailsMap.get(key);
                if(!tab)return;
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
                    const hasAction=key===preferred;
                    if(key==='source_integrity'){
                        if(!hasAction){
                            const offer=preferred==='ai'?(source.offer_id||record.latest_offer_id):(record.latest_offer_id||source.offer_id);
                            panel.append(model.renderSupplierMessage(offer,{
                                url:source.source_post_url||source.source_url||record.source_post_url,
                                text:source.original_message,timestamp:source.source_timestamp||source.message_timestamp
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
                    else if(key==='storefront'){
                        panel.append(el('p',model.wooLabel(model.wooState(product))));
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
                        if (key==='status') {
                            // G3: while an autopilot hold stands, publication
                            // cannot work — show the request as disabled with
                            // the hold's reason instead of inviting a click
                            // that will fail. The hold shown is the one the
                            // «نیازمند تصمیم» notice already shows, so the
                            // card cannot disagree with itself.
                            const hold = model.autopilotHold ? model.autopilotHold(product) : null;
                            if (record.publication_needed && hold) {
                                panel.append(el('p',`انتشار متوقف است: ${hold.reason||'توقف پذیرش ثبت شده است.'}`,'notice notice-warning'));
                                const disabledBtn=button('درخواست انتشار',()=>{},'md-button md-primary');
                                disabledBtn.disabled=true;
                                panel.append(disabledBtn);
                            } else if (record.publication_needed) panel.append(button('درخواست انتشار',async event=>{
                                const control=event.currentTarget;control.disabled=true;
                                try {await model.requestPublication(product);} catch (error) {loading(false,error.message,'error');control.disabled=false;}
                            },'md-button md-primary'));
                            else {
                                if (priceOffers.length) panel.append(button('بررسی قیمت عادی',()=>activate('market_prices')));
                                if (record.latest_offer_id&&product.product_id) panel.append(recoveryAction(product,'بازبینی مشخصات برای انتشار'));
                                else panel.append(button('یافتن پیام تأمین‌کننده',()=>navigate('sources',product),'md-button md-primary'));
                            }
                        }
                        if (key==='supplier_prices'&&record.sale_offer_blocker==='supplier_price'&&record.latest_offer_id&&product.product_id)
                            panel.append(recoveryAction(product,'بازبینی قیمت از پیام تأمین‌کننده'));
                        if (key==='supplier_prices'&&!product.supplierPrices.length&&!record.latest_offer_id)
                            panel.append(button('یافتن پیام تأمین‌کننده',()=>navigate('sources',product),'md-button md-primary'));
                        panel.append(button('کنارگذاشتن این کار',()=>dismissTask(model.dismissalTask(product,key)),'md-link md-muted'));
                    }
                    // G3: a hold-routed product keeps its status tab (added to
                    // the tab bar above), but the tab is not the preferred
                    // action, so the action block above is skipped. Render the
                    // disabled publish button + the hold's cause reason here,
                    // so the owner sees why publication is not available.
                    if (key==='status' && !hasAction && record.publication_needed) {
                        const route = model.holdRoute ? model.holdRoute(product) : null;
                        if (route) {
                            panel.append(el('p',`انتشار متوقف است: ${route.reason||'توقف پذیرش ثبت شده است.'}`,'notice notice-warning'));
                            const disabledBtn=button('درخواست انتشار',()=>{},'md-button md-primary');
                            disabledBtn.disabled=true;
                            panel.append(disabledBtn);
                        }
                    }
                    // G4: a 'next' product's status tab is not the preferred
                    // action either, so the action block above is skipped —
                    // render the same publication check, or the tab the
                    // first-view «بررسی انتشار» button opens is empty. A
                    // nextDeadEnd product has no hold route (the G3 router
                    // would have sent it to the hold's cause instead), so
                    // the hold case here is defensive only.
                    if (key==='status' && !hasAction && nextDeadEnd(product)) {
                        const hold = model.autopilotHold ? model.autopilotHold(product) : null;
                        if (hold) {
                            panel.append(el('p',`انتشار متوقف است: ${hold.reason||'توقف پذیرش ثبت شده است.'}`,'notice notice-warning'));
                            const disabledBtn=button('درخواست انتشار',()=>{},'md-button md-primary');
                            disabledBtn.disabled=true;
                            panel.append(disabledBtn);
                        } else if (record.publication_needed) {
                            panel.append(button('درخواست انتشار',async event=>{
                                const control=event.currentTarget;control.disabled=true;
                                try {await model.requestPublication(product);} catch (error) {loading(false,error.message,'error');control.disabled=false;}
                            },'md-button md-primary'));
                        } else {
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
                    references:'تطبیق کالا و قیمت واحد یا بسته',supplier_prices:'اعتبار قیمت تأمین‌کننده',
                    conflicts:'اختلاف داده‌های ذخیره‌شده',holds:'توقف‌های انتشار',status:'دلیل وضعیت انتشار',
                    market_prices:'قیمت پیشنهادی، منبع و زمان بررسی',
                    product_messages:'انتخاب پیام ورودی برای همین کالا',
                    stock:'پیام جدید دربارهٔ موجودی تأمین‌کننده',storefront:'آنچه در ووکامرس دیده یا قابل‌خرید است'
                }[key];
                tab.id=`${panelHost.id}-${key}`;tab.setAttribute('role','tab');
                tab.setAttribute('aria-controls',panelHost.id);tab.setAttribute('aria-selected','false');
                tab.tabIndex=index===0?0:-1;
                if(key===preferred){tab.dataset.attention='true';tab.setAttribute('aria-label',`${title}؛ نیازمند اقدام`);}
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
            const report=el('section',null,'md-source-context');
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
            const view=el('section');view.append(el('h1','وضعیت سیستم'));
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
                if(hooks.pageUrls[key]){const link=el('a',label,'md-utility-link');link.href=hooks.pageUrls[key];utilities.append(link);}
            });view.append(utilities);return view;
        }
        // The funnel's drill-in: show the Products list filtered to one
        // step (and one reason, when given). Read-only navigation — it only
        // sets the list filters, never product state.
        function openStepFilter(key,reason) {
            clearSelection();
            state.scope='all';state.action='';state.focus='';state.search='';state.channel='';
            state.step=key;state.stepReason=reason||'';state.limit=24;
            navigate('products');
        }
        // Streamline funnel («مسیر انتشار», owner request 2026-11-26): one
        // screen showing, for each of the 7 publication steps, how many
        // products are stuck there, why, and what to do. The counts come
        // from streamlineFunnel — the same step-trace evaluation the card
        // renders — so the funnel and the cards cannot disagree. Every
        // button only navigates to the filtered Products list; nothing here
        // changes any product state.
        function streamlineView() {
            const view=el('section',null,'md-streamline');
            const title=el('div',null,'md-page-heading');
            const copy=el('div');copy.append(el('h1','مسیر انتشار'));
            title.append(copy);
            const stamp=model.data.product_status?.generated_at;
            if(stamp)title.append(el('small',`آخرین دریافت: ${model.formatDate(stamp)}`,'md-last-read'));
            view.append(title);
            const funnel=streamlineFunnel(model.products,product=>model.autopilotHold?model.autopilotHold(product):null);
            const bottleneckEntry=funnel.bottleneck?funnel.steps.find(item=>item.key===funnel.bottleneck):null;
            const summaryParts=[`${fa(funnel.total)} کالا`,
                funnel.published>0?`${fa(funnel.published)} منتشر شده`:'',
                funnel.flowing>0?`${fa(funnel.flowing)} در جریان`:''];
            let summaryText=summaryParts.filter(Boolean).join(' · ');
            if(bottleneckEntry){
                summaryText+=` · بیشترین گلوگاه: ${bottleneckEntry.label} — ${fa(bottleneckEntry.count)} کالا`;
                if(funnel.topReason)summaryText+=`؛ بیشترشان (${fa(funnel.topReason.count)}) ${funnel.topReason.label}`;
            } else {
                summaryText+=' · هیچ گلوگاهی نیست؛ همهٔ کالاها یا منتشر شده‌اند یا در جریان‌اند.';
            }
            view.append(el('p',summaryText,'md-streamline-summary'));
            if(funnel.untraced>0)view.append(el('p',`${fa(funnel.untraced)} کالا ردپای مرحله ندارند؛ در شمارش مرحله‌ها نیستند.`,'md-streamline-note'));
            const flow=el('div',null,'md-funnel');
            flow.dir='ltr';
            funnel.steps.forEach((entry,index)=>{
                if(index>0)flow.append(el('span','→','md-funnel-arrow'));
                const block=el('section',null,'md-funnel-step'
                    +(entry.key===funnel.bottleneck?' md-funnel-step--bottleneck':'')
                    +(entry.count===0?' md-funnel-step--empty':''));
                block.dir='rtl';
                block.append(el('span',fa(index+1),'md-funnel-number'));
                block.append(el('h2',entry.label));
                block.append(el('p',fa(entry.count),'md-funnel-count'));
                if(entry.key===funnel.bottleneck)block.append(el('span','گلوگاه','md-funnel-bottleneck'));
                if(entry.reasons.length){
                    const reasons=el('ul',null,'md-funnel-reasons');
                    entry.reasons.forEach(reason=>{
                        const item=el('li');
                        item.append(button(`${reason.label} · ${fa(reason.count)}`,()=>openStepFilter(entry.key,reason.key),'md-link'));
                        reasons.append(item);
                    });
                    block.append(reasons);
                }
                if(entry.count>0)block.append(button(entry.action,()=>openStepFilter(entry.key,''),'md-button md-primary'));
                flow.append(block);
            });
            view.append(flow);
            return view;
        }
        function paint() {
            navButtons.forEach((button,key)=>button.setAttribute('aria-current',key===state.view?'page':'false'));
            // Keep the active tab visible in the horizontally scrollable nav row:
            // on a narrow screen the active tab can sit off the edge.
            // block:'nearest' so this never scrolls the page vertically.
            navButtons.get(state.view)?.scrollIntoView({block:'nearest',inline:'nearest'});
            if(!model&&['products','system','streamline'].includes(state.view)) {
                main.replaceChildren(state.view==='system'?systemActivity:el('p','در حال دریافت محصولات…'));
                return;
            }
            if(state.view==='products')main.replaceChildren(productsView());
            else if(state.view==='streamline')main.replaceChildren(streamlineView());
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
            if(['products','sources','references','system','pricing','streamline'].includes(view)) {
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
            clearSelection(true);
            state.scope='ready';state.action='';state.focus='';state.search='';state.channel='';
            navigate('products');
            hooks.refresh();
        }
        async function reviewInboxItem(kind,id,fallbackProduct='') {
            clearSelection(true);
            state.scope='all';state.action='';state.search='';state.channel='';state.risk='';state.held=false;state.step='';state.stepReason='';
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
