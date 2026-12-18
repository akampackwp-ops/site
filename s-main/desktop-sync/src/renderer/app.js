const $ = selector => document.querySelector(selector);
const dialog = $('#profile-dialog');
const form = $('#profile-form');
const tabs = $('#site-tabs-list');
const workspace = $('#workspace');
let profiles = [];
let activeId = null;
const scanResults = new Map();
const sftpResults = new Map();
const ftpsResults = new Map();
const dataSyncViews = new Map();

function make(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
}

function fieldValue(id) {
  return $(id).value.trim();
}

function showError(message = '') {
  $('#form-error').textContent = message;
}

function renderTabs() {
  tabs.replaceChildren();
  if (!profiles.length) {
    tabs.append(make('span', 'tabs-empty', 'هنوز سایتی اضافه نشده است'));
    return;
  }
  profiles.forEach(profile => {
    const tab = make('button', `site-tab${profile.id === activeId ? ' active' : ''}`, profile.name);
    tab.type = 'button';
    tab.title = profile.localRoot;
    tab.addEventListener('click', () => {
      activeId = profile.id;
      render();
    });
    tabs.append(tab);
  });
}

function renderWorkspace() {
  workspace.replaceChildren();
  const profile = profiles.find(item => item.id === activeId);
  if (!profile) {
    workspace.append(make('div', 'welcome-icon', '⇄'));
    workspace.append(make('h1', '', 'همه سایت‌ها، یک‌جا'));
    workspace.append(make('p', '', profiles.length
      ? 'یک سایت را از تب‌های بالا انتخاب کن.'
      : 'برای شروع، اولین سایت را اضافه کن. مسیر لوکال و اطلاعات اتصال هر سایت جداگانه ذخیره می‌شود.'));
    const add = make('button', 'primary-button', '＋ افزودن اولین سایت');
    add.type = 'button';
    add.addEventListener('click', openNewProfile);
    workspace.append(add);
    return;
  }

  const heading = make('div', 'site-heading');
  const titleGroup = make('div');
  titleGroup.append(make('span', 'eyebrow', 'پروفایل انتخاب‌شده'));
  titleGroup.append(make('h1', '', profile.name));
  titleGroup.append(make('p', 'muted', profile.publicUrl || 'آدرس عمومی ثبت نشده است'));
  const actions = make('div', 'site-actions');
  const edit = make('button', 'secondary-button', 'ویرایش تنظیمات');
  edit.type = 'button';
  edit.addEventListener('click', () => openEditProfile(profile));
  const remove = make('button', 'danger-button', 'حذف پروفایل');
  remove.type = 'button';
  remove.addEventListener('click', () => removeProfile(profile));
  actions.append(edit, remove);
  heading.append(titleGroup, actions);
  workspace.append(heading);

  const details = make('div', 'details-grid');
  const entries = [
    ['پوشه لوکال', profile.localRoot],
    ['نوع اتصال', profile.transport.toUpperCase()],
    ['میزبان هاست', profile.remoteHost || 'تنظیم نشده'],
    ['پورت', String(profile.port)],
    ['مسیر مقصد', profile.remoteRoot || 'تنظیم نشده'],
    ['نام کاربری', profile.username || 'تنظیم نشده'],
    ['وضعیت رمز اتصال', profile.hasCredential ? 'رمز به‌صورت امن ذخیره شده' : 'رمزی ذخیره نشده'],
    ['الگوهای استثنا', String((profile.excludePatterns || []).length)],
    ['مسیرهای محافظت‌شده سفارشی', String((profile.protectedPatterns || []).length)],
    ['اثر انگشت کلید میزبان', profile.trustedHostFingerprint || 'هنوز تأیید نشده']
  ];
  entries.forEach(([label, value]) => {
    const card = make('article', 'detail-card');
    card.append(make('span', 'detail-label', label));
    card.append(make('strong', 'detail-value', value));
    details.append(card);
  });
  workspace.append(details);

  const apiKeyArea = make('section', 'scan-area api-key-area');
  apiKeyArea.append(make('strong', '', 'احراز هویت API همگام‌سازی داده'));
  apiKeyArea.append(make('p', 'scan-status', profile.hasApiKey
    ? 'یک کلید API برای این سایت به‌صورت رمزگذاری‌شده روی این دستگاه ذخیره شده است.'
    : 'کلیدی ذخیره نشده است. کلید را از پنل مدیریت سایت صادر کن؛ این برنامه کلید جدید صادر نمی‌کند.'));
  const apiKeyInput = make('input', 'api-key-input');
  apiKeyInput.type='password'; apiKeyInput.autocomplete='new-password'; apiKeyInput.spellcheck=false; apiKeyInput.maxLength=47;
  apiKeyInput.placeholder='کلید صادرشده با پیشوند ssk_'; apiKeyInput.setAttribute('aria-label','کلید API صادرشده از پنل سایت');
  const apiKeyActions=make('div','api-key-actions');
  const saveApiKeyButton=make('button','primary-button',profile.hasApiKey?'جایگزینی کلید API':'ذخیره امن کلید API');saveApiKeyButton.type='button';
  saveApiKeyButton.addEventListener('click',async()=>{saveApiKeyButton.disabled=true;try{const result=await window.desktopSync.saveApiKey(profile.id,apiKeyInput.value.trim());if(result.status==='saved'){apiKeyInput.value='';await loadProfiles();}}catch(error){apiKeyArea.querySelector('.scan-status').textContent=error.message||'ذخیره کلید انجام نشد.';}finally{saveApiKeyButton.disabled=false;}});
  apiKeyActions.append(saveApiKeyButton);
  if(profile.hasApiKey){const removeApiKeyButton=make('button','danger-button','حذف کلید از این دستگاه');removeApiKeyButton.type='button';removeApiKeyButton.addEventListener('click',async()=>{removeApiKeyButton.disabled=true;try{const result=await window.desktopSync.removeApiKey(profile.id);if(result.status==='removed')await loadProfiles();}catch(error){apiKeyArea.querySelector('.scan-status').textContent=error.message||'حذف کلید انجام نشد.';removeApiKeyButton.disabled=false;}});apiKeyActions.append(removeApiKeyButton);}
  apiKeyArea.append(apiKeyInput,apiKeyActions);workspace.append(apiKeyArea);

  const dataSyncArea=make('section','scan-area data-sync-area');
  dataSyncArea.append(make('strong','','همگام‌سازی انتخابی داده‌ها'));
  const dataSyncStatus=make('p','scan-status','برای دریافت فهرست مجموعه‌ها، API امن سایت باید نصب و کلید API معتبر ذخیره شده باشد.');
  const dataSyncToolbar=make('div','data-sync-toolbar');
  const discoverDataButton=make('button','primary-button','بررسی API و مجموعه‌های قابل همگام‌سازی');discoverDataButton.type='button';
  const saveSelectionButton=make('button','secondary-button','ذخیره انتخاب‌ها');saveSelectionButton.type='button';saveSelectionButton.disabled=true;
  dataSyncToolbar.append(discoverDataButton,saveSelectionButton);
  const collectionList=make('div','data-sync-collections');
  const dataSyncPreview=make('div','data-sync-preview');
  const view=dataSyncViews.get(profile.id)||{collections:null,selected:[],preview:null,changePreview:null};
  dataSyncViews.set(profile.id,view);
  const renderQueueSummary=async()=>{try{const q=await window.desktopSync.getDataQueueStatus(profile.id);dataSyncStatus.textContent='صف داده رمزگذاری‌شده · Outbox معلق: '+q.outbox.queued+' · Inbox در انتظار اعمال محلی: '+q.inbox.pending+' · صفحه‌های تأییدشده: '+q.inbox.applied;}catch(error){dataSyncStatus.textContent=error.message||'خواندن وضعیت صف داده ناموفق بود.';}};
  const renderDataPreview=()=>{
    dataSyncPreview.replaceChildren();
    if(!view.preview)return;
    const p=view.preview;
    dataSyncPreview.append(make('p','data-sync-note','مجموعه: '+p.collection+' · رکوردهای صفحه: '+p.recordCount+' · tombstone: '+(p.tombstoneCount||0)+' · snapshot: '+p.snapshotRevision));
    p.records.forEach(record=>{
      const card=make('article','data-record-card'),heading=make('div','data-record-heading');
      heading.append(make('strong','',record.id),make('span','data-record-state',record.state==='deleted'?'حذف منطقی · بدون حذف فیزیکی':'فعال'));
      card.append(heading,make('p','data-record-meta','Revision: '+record.revision+' · '+new Date(record.updatedAt).toLocaleString('fa-IR')+(record.deletedAt?' · حذف: '+new Date(record.deletedAt).toLocaleString('fa-IR'):'')));
      card.append(make('pre','data-record-body',record.dataPreview));dataSyncPreview.append(card);
    });
    if(p.recordCount>p.records.length)dataSyncPreview.append(make('p','data-sync-note','فقط '+p.records.length+' رکورد اول برای پیش‌نمایش نمایش داده شده‌اند.'));
    dataSyncPreview.append(make('p','data-sync-warning','این صفحه در Inbox رمزگذاری‌شده ذخیره شده است. رکوردهای حذف‌شده فقط به‌صورت tombstone نگهداری می‌شوند؛ هیچ حذف فیزیکی انجام نمی‌شود. تا اعمال محلی و تأیید صفحه، cursor جلو نمی‌رود و صفحه بعدی دریافت نمی‌شود.'));
  };
  const renderCollections=()=>{
    collectionList.replaceChildren();
    if(!view.collections)return;
    view.collections.forEach(c=>{
      const row=make('div','data-collection-row'),label=make('label','data-collection-label');
      const check=make('input','');check.type='checkbox';check.checked=view.selected.includes(c.name);check.disabled=!c.pullEnabled;let fetchButton=null;
      check.addEventListener('change',()=>{view.selected=check.checked?[...view.selected,c.name]:view.selected.filter(x=>x!==c.name);saveSelectionButton.disabled=false;if(fetchButton)fetchButton.disabled=!c.pullEnabled||!view.selected.includes(c.name);});
      const info=make('span','data-collection-info');
      info.append(make('strong','',c.label||c.name),make('small','',c.name+' · '+(c.syncDirection==='pull-only'?'دریافت از سایت':c.syncDirection==='bidirectional'?'دوطرفه':'فقط ارسال')+' · '+c.readableFields.length+' فیلد قابل‌خواندن'));
      label.append(check,info);row.append(label);
      fetchButton=make('button','secondary-button','دریافت صفحه');fetchButton.type='button';fetchButton.disabled=!c.pullEnabled||!view.selected.includes(c.name);
      fetchButton.addEventListener('click',async()=>{fetchButton.disabled=true;fetchButton.textContent='در حال دریافت…';dataSyncStatus.textContent='در حال دریافت صفحه رمزگذاری‌شده از '+c.name+'…';try{const result=await window.desktopSync.fetchDataCollectionPage(profile.id,c.name);view.preview=result.page||null;view.changePreview=null;if(result.status==='snapshot-complete')dataSyncStatus.textContent='صفحه‌بندی snapshot فعلی تمام شده است؛ برای شروع snapshot تازه ابتدا صفحه‌های فعلی باید در مرحله اعمال داده نهایی شوند.';else dataSyncStatus.textContent=result.status==='pending-existing'?'صفحه ذخیره‌شده قبلی از Inbox بازیابی شد.':'صفحه با موفقیت دریافت و در Inbox رمزگذاری‌شده ذخیره شد.';renderDataPreview();await renderQueueSummary();refreshDatabaseOverview();}catch(error){dataSyncStatus.textContent=error.message||'دریافت داده ناموفق بود.';}finally{fetchButton.disabled=!c.pullEnabled||!view.selected.includes(c.name);fetchButton.textContent='دریافت صفحه';}});
      row.append(fetchButton);collectionList.append(row);
    });
    saveSelectionButton.disabled=false;
  };
  discoverDataButton.addEventListener('click',async()=>{discoverDataButton.disabled=true;discoverDataButton.textContent='در حال بررسی…';dataSyncStatus.textContent='در حال مذاکره با API امن سایت…';try{const result=await window.desktopSync.discoverDataCollections(profile.id);view.collections=result.collections;const saved=await window.desktopSync.getDataSyncSettings(profile.id);view.selected=saved.selectedCollections.filter(name=>result.collections.some(c=>c.name===name&&c.pullEnabled));renderCollections();renderDatabaseCollections();dataSyncStatus.textContent='API نسخه '+result.apiVersion+' · '+result.collections.length+' مجموعه اعلام شد. فقط مجموعه‌های allowlistشده قابل انتخاب هستند.';await renderQueueSummary();}catch(error){dataSyncStatus.textContent=error.message||'بررسی API ناموفق بود.';}finally{discoverDataButton.disabled=false;discoverDataButton.textContent='بررسی دوباره API و مجموعه‌ها';}});
  saveSelectionButton.addEventListener('click',async()=>{saveSelectionButton.disabled=true;try{const result=await window.desktopSync.saveDataCollectionSelection(profile.id,view.selected);view.selected=result.selectedCollections;dataSyncStatus.textContent='انتخاب '+result.selectedCollections.length+' مجموعه ذخیره شد.';renderCollections();renderDatabaseCollections();}catch(error){dataSyncStatus.textContent=error.message||'ذخیره انتخاب‌ها ناموفق بود.';saveSelectionButton.disabled=false;}});
  dataSyncArea.append(dataSyncStatus,dataSyncToolbar,collectionList,dataSyncPreview);workspace.append(dataSyncArea);
  renderDataPreview();
  window.desktopSync.getDataSyncSettings(profile.id).then(saved=>{view.selected=saved.selectedCollections;if(view.collections){renderCollections();renderDatabaseCollections();}}).catch(error=>{dataSyncStatus.textContent=error.message||'خواندن تنظیمات همگام‌سازی ناموفق بود.';});
  renderQueueSummary();

  const databaseArea=make('section','scan-area database-area');
  databaseArea.append(make('strong','','مدیریت دیتابیس و پیش‌نمایش تغییرات'));
  const databaseStatus=make('p','scan-status','در حال خواندن وضعیت دیتابیس محلی…');
  const databaseToolbar=make('div','data-sync-toolbar');
  const collectionPicker=make('select','database-collection-picker');
  collectionPicker.setAttribute('aria-label','مجموعه برای پیش‌نمایش تغییرات');
  const previewChangesButton=make('button','primary-button','پیش‌نمایش تغییرات صفحه دریافتی');previewChangesButton.type='button';previewChangesButton.disabled=true;
  const refreshDatabaseButton=make('button','secondary-button','به‌روزرسانی وضعیت دیتابیس');refreshDatabaseButton.type='button';
  databaseToolbar.append(collectionPicker,previewChangesButton,refreshDatabaseButton);
  const changePreviewArea=make('div','data-sync-preview');
  const statusLabels={'unchanged':'بدون تغییر','remote-only-change':'تغییر در سایت','remote-only-create':'رکورد جدید در سایت','same-change':'تغییر یکسان','same-create':'ایجاد یکسان','conflict':'تعارض','incomplete':'اطلاعات ناکافی','local-only-change':'تغییر محلی','local-only-create':'ایجاد محلی'};
  const renderDatabaseCollections=()=>{
    collectionPicker.replaceChildren();
    const available=(view.collections||[]).filter(c=>c.pullEnabled&&view.selected.includes(c.name));
    available.forEach(c=>{const option=make('option','',c.label+' ('+c.name+')');option.value=c.name;collectionPicker.append(option);});
    previewChangesButton.disabled=!available.length;
  };
  const renderChangePreview=()=>{
    changePreviewArea.replaceChildren();const p=view.changePreview;if(!p)return;
    const counts=Object.entries(p.counts).map(([key,value])=>(statusLabels[key]||key)+': '+value).join(' · ');
    changePreviewArea.append(make('p','data-sync-note','مجموعه: '+p.collection+' · رکوردهای صفحه: '+p.remoteRecords+' · دارای baseline: '+p.baselineRecordsMatched+' · '+counts));
    p.records.forEach(record=>{
      const card=make('article','data-record-card'),heading=make('div','data-record-heading');
      heading.append(make('strong','',record.recordId),make('span','data-record-state',statusLabels[record.status]||record.status));
      card.append(heading,make('p','data-record-meta','علت: '+record.reason+' · revision سایت: '+(record.remoteRevision||'—')+(record.remoteDeletedAt?' · حذف منطقی: '+record.remoteDeletedAt:'')));
      if(record.remoteDataPreview)card.append(make('pre','data-record-body',record.remoteDataPreview));
      changePreviewArea.append(card);
    });
    if(!p.records.length)changePreviewArea.append(make('p','data-sync-note','رکورد قابل مقایسه‌ای در این صفحه وجود ندارد.'));
    changePreviewArea.append(make('p','data-sync-warning','این پیش‌نمایش فقط snapshot سایت را با baseline ثبت‌شده مقایسه می‌کند؛ هنوز دیتابیس واقعی محلی برنامه/WordPress خوانده یا تغییر داده نمی‌شود. هیچ رکوردی اعمال یا حذف نمی‌شود و cursor نیز جلو نمی‌رود.'));
  };
  const refreshDatabaseOverview=async()=>{
    refreshDatabaseButton.disabled=true;
    try{
      const result=await window.desktopSync.getDataDatabaseOverview(profile.id),c=result.database.counts,q=result.queue;
      databaseStatus.textContent='SQLite محلی · schema v'+result.database.schemaVersion+' · baseline: '+c.records+' · tombstone: '+c.tombstones+' · تعارض ثبت‌شده: '+c.conflicts+' · cursor دیتابیس: '+c.cursors+' · Inbox pending: '+q.inbox.pending+' · Outbox queued: '+q.outbox.queued;
    }catch(error){databaseStatus.textContent=error.message||'خواندن وضعیت دیتابیس ناموفق بود.';}
    finally{refreshDatabaseButton.disabled=false;}
  };
  previewChangesButton.addEventListener('click',async()=>{
    const collection=collectionPicker.value;if(!collection)return;
    previewChangesButton.disabled=true;previewChangesButton.textContent='در حال مقایسه…';databaseStatus.textContent='در حال مقایسه صفحه pending با baseline رمزگذاری‌شده…';
    try{view.changePreview=await window.desktopSync.previewDataCollectionPage(profile.id,collection);renderChangePreview();databaseStatus.textContent='پیش‌نمایش فقط‌خواندنی آماده شد؛ هیچ تغییری اعمال نشد.';}
    catch(error){view.changePreview=null;renderChangePreview();databaseStatus.textContent=error.message||'ساخت پیش‌نمایش ناموفق بود.';}
    finally{previewChangesButton.disabled=!collectionPicker.value;previewChangesButton.textContent='پیش‌نمایش دوباره تغییرات';}
  });
  collectionPicker.addEventListener('change',()=>{view.changePreview=null;renderChangePreview();});
  refreshDatabaseButton.addEventListener('click',refreshDatabaseOverview);
  databaseArea.append(databaseStatus,databaseToolbar,changePreviewArea);workspace.append(databaseArea);
  renderDatabaseCollections();renderChangePreview();refreshDatabaseOverview();

  const sftpArea = make('section', 'sftp-area');
  const sftpHeading = make('strong', '', 'بررسی امن اتصال SFTP');
  const sftpButton = make('button', 'primary-button', 'بررسی اتصال SFTP');
  sftpButton.type = 'button';
  sftpButton.disabled = profile.transport !== 'sftp';
  const sftpStatus = make('p', 'sftp-status',
    profile.transport === 'sftp'
      ? (profile.trustedHostFingerprint ? 'اثر انگشت کلید میزبان برای این سایت ثبت شده است؛ اتصال را بررسی کن.' : 'ابتدا کلید میزبان باید با منبع مستقل تأیید شود؛ تا آن زمان اتصال پذیرفته نمی‌شود.')
      : 'این بررسی فقط برای پروفایل‌هایی با نوع اتصال SFTP فعال است.');
  const renderSftpResult = result => {
    if (!result) return;
    sftpStatus.textContent = result.message +
      (result.fingerprint ? ' اثر انگشت: ' + result.fingerprint : '') +
      (result.remoteEntryCount !== undefined ? ' | تعداد ورودی‌های مسیر مقصد: ' + result.remoteEntryCount : '');
    const existing = sftpArea.querySelector('.trust-host-key');
    if (existing) existing.remove();
    if (result.code === 'HOST_KEY_UNTRUSTED' && result.fingerprint) {
      const trust = make('button', 'secondary-button trust-host-key', 'تأیید این اثر انگشت');
      trust.type = 'button';
      trust.addEventListener('click', async () => {
        const accepted = window.confirm(
          'فقط در صورتی ادامه بده که اثر انگشت زیر را از پنل هاست یا پشتیبانی رسمی، مستقل بررسی کرده باشی.\n\n' +
          result.fingerprint + '\n\nآیا این کلید میزبان را برای همین سایت تأیید می‌کنی؟'
        );
        if (!accepted) return;
        trust.disabled = true;
        try {
          await window.desktopSync.trustSftpHostKey(profile.id, result.fingerprint);
          sftpResults.set(profile.id, {
            code: 'HOST_KEY_TRUSTED',
            message: 'اثر انگشت برای این سایت ذخیره شد. اکنون دوباره اتصال را بررسی کن.'
          });
          await loadProfiles();
        } catch (error) {
          sftpStatus.textContent = error.message || 'تأیید اثر انگشت انجام نشد.';
          trust.disabled = false;
        }
      });
      sftpArea.append(trust);
    }
  };
  sftpButton.addEventListener('click', async () => {
    sftpButton.disabled = true;
    sftpButton.textContent = 'در حال اتصال…';
    sftpStatus.textContent = 'در حال بررسی کلید میزبان و دسترسی مسیر مقصد…';
    try {
      const result = await window.desktopSync.testSftp(profile.id);
      sftpResults.set(profile.id, result);
      renderSftpResult(result);
    } catch (error) {
      sftpStatus.textContent = error.message || 'بررسی اتصال انجام نشد.';
    } finally {
      sftpButton.disabled = profile.transport !== 'sftp';
      sftpButton.textContent = 'بررسی دوباره اتصال SFTP';
    }
  });
  sftpArea.append(sftpHeading, sftpButton, sftpStatus);
  renderSftpResult(sftpResults.get(profile.id));
  workspace.append(sftpArea);


  const ftpsArea = make('section', 'sftp-area');
  const ftpsHeading = make('strong', '', 'بررسی اتصال امن FTPS');
  const ftpsButton = make('button', 'primary-button', 'بررسی اتصال FTPS');
  ftpsButton.type = 'button';
  ftpsButton.disabled = profile.transport !== 'ftps';
  const ftpsStatus = make('p', 'sftp-status',
    profile.transport === 'ftps' ? 'اتصال فقط با TLS و اعتبارسنجی گواهی معتبر انجام می‌شود.' : 'این بررسی فقط برای پروفایل‌هایی با نوع اتصال FTPS فعال است.');
  const renderFtpsResult = result => {
    if (result) ftpsStatus.textContent = result.message +
      (result.remoteEntryCount !== undefined ? ' | تعداد ورودی‌های مسیر مقصد: ' + result.remoteEntryCount : '');
  };
  ftpsButton.addEventListener('click', async () => {
    ftpsButton.disabled = true; ftpsButton.textContent = 'در حال اتصال…';
    ftpsStatus.textContent = 'در حال برقراری TLS و بررسی گواهی و مسیر مقصد…';
    try {
      const result = await window.desktopSync.testFtps(profile.id);
      ftpsResults.set(profile.id, result); renderFtpsResult(result);
    } catch (error) { ftpsStatus.textContent = error.message || 'بررسی اتصال FTPS انجام نشد.'; }
    finally { ftpsButton.disabled = profile.transport !== 'ftps'; ftpsButton.textContent = 'بررسی دوباره اتصال FTPS'; }
  });
  ftpsArea.append(ftpsHeading, ftpsButton, ftpsStatus);
  renderFtpsResult(ftpsResults.get(profile.id));
  workspace.append(ftpsArea);

  let invalidateTransferPlan = () => {};
  const scanArea = make('section', 'scan-area');
  const scanButton = make('button', 'primary-button', 'اسکن فایل‌های پوشه لوکال');
  scanButton.type = 'button';
  const scanStatus = make('p', 'scan-status', 'برای ساخت manifest محلی، اسکن را اجرا کن. فایل‌های حساس فقط metadata می‌گیرند و محتوایشان hash نمی‌شود.');
  scanButton.addEventListener('click', async () => {
    scanButton.disabled = true;
    scanButton.textContent = 'در حال اسکن…';
    scanStatus.textContent = 'در حال پیمایش پوشه و محاسبه SHA-256 فایل‌های مجاز…';
    try {
      const result = await window.desktopSync.scanLocal(profile.id);
      scanResults.set(profile.id, result);
      invalidateTransferPlan();
      const s = result.summary;
      scanStatus.textContent = 'اسکن ' + new Date(result.createdAt).toLocaleString('fa-IR') +
        ' | فایل‌ها: ' + s.files + ' | قابل مدیریت و hash شده: ' + s.managed +
        ' | محافظت‌شده: ' + s.protected + ' | مستثنا: ' + s.excluded +
        ' | symlink ردشده: ' + s.symlinksSkipped +
        ' | حجم hash شده: ' + (s.hashedBytes / 1024 / 1024).toFixed(2) + ' MB';
    } catch (error) {
      scanStatus.textContent = 'اسکن کامل نشد و manifest قبلی حفظ شد: ' + (error.message || 'خطای نامشخص');
    } finally {
      scanButton.disabled = false;
      scanButton.textContent = 'اسکن دوباره پوشه لوکال';
    }
  });
  const previous = scanResults.get(profile.id);
  if (previous) {
    const s = previous.summary;
    scanStatus.textContent = 'آخرین اسکن ' + new Date(previous.createdAt).toLocaleString('fa-IR') +
      ' | فایل‌ها: ' + s.files + ' | قابل مدیریت: ' + s.managed +
      ' | محافظت‌شده: ' + s.protected + ' | مستثنا: ' + s.excluded;
  }
  scanArea.append(scanButton, scanStatus);
  workspace.append(scanArea);


  const remoteScanArea = make('section', 'scan-area');
  const remoteScanButton = make('button', 'primary-button', 'اسکن فایل‌های هاست (Remote)');
  remoteScanButton.type = 'button';
  remoteScanButton.disabled = profile.transport === 'sftp' && !profile.trustedHostFingerprint;
  const remoteScanStatus = make('p', 'scan-status', profile.transport === 'sftp' && !profile.trustedHostFingerprint
    ? 'برای اسکن ریموت ابتدا کلید میزبان SFTP را تأیید کن.'
    : 'اسکن فقط‌خواندنی هاست؛ فایل‌ها منتقل یا تغییر داده نمی‌شوند.');
  remoteScanButton.addEventListener('click', async () => {
    remoteScanButton.disabled = true; remoteScanButton.textContent = 'در حال اسکن هاست…';
    remoteScanStatus.textContent = 'در حال فهرست‌کردن فایل‌ها و محاسبه SHA-256 فایل‌های مجاز…';
    try {
      const result = await window.desktopSync.scanRemote(profile.id);
      invalidateTransferPlan();
      const s = result.summary;
      remoteScanStatus.textContent = 'اسکن ریموت ' + new Date(result.createdAt).toLocaleString('fa-IR') +
        ' | فایل‌ها: ' + s.files + ' | مدیریت‌شده: ' + s.managed + ' | محافظت‌شده: ' + s.protected +
        ' | مستثنا: ' + s.excluded + ' | symlink ردشده: ' + s.symlinksSkipped +
        ' | حجم hash شده: ' + (s.hashedBytes / 1024 / 1024).toFixed(2) + ' MB';
    } catch (error) { remoteScanStatus.textContent = 'اسکن ریموت کامل نشد: ' + (error.message || 'خطای نامشخص'); }
    finally { remoteScanButton.disabled = profile.transport === 'sftp' && !profile.trustedHostFingerprint; remoteScanButton.textContent = 'اسکن دوباره فایل‌های هاست'; }
  });
  remoteScanArea.append(remoteScanButton, remoteScanStatus);
  workspace.append(remoteScanArea);


  const compareArea = make('section', 'scan-area');
  compareArea.append(make('strong', '', 'مقایسه سه‌طرفه فایل‌ها'));
  const baselineButton = make('button', 'secondary-button', 'ثبت baseline مشترک اولیه');
  baselineButton.type = 'button';
  const verifyBaselineButton = make('button', 'secondary-button', 'راستی‌آزمایی انتقال و ثبت baseline جدید');
  verifyBaselineButton.type = 'button';
  const compareButton = make('button', 'primary-button', 'مقایسه با baseline');
  compareButton.type = 'button';
  const compareStatus = make('p', 'scan-status', 'ابتدا اسکن لوکال و ریموت را اجرا کن. baseline فقط وقتی ثبت می‌شود که فایل‌های دو سمت کاملاً یکسان باشند.');
  const compareToolbar = make('div', 'compare-toolbar');
  const filterSelect = make('select', 'compare-filter');
  [
    ['all','همه تغییرات'],['conflict','فقط تعارض‌ها'],['add','افزودن‌ها'],
    ['modify','ویرایش‌ها'],['delete','حذف‌ها'],['rename','تغییر نام‌ها'],
    ['protected','مسیرهای محافظت‌شده'],['uncomparable','غیرقابل‌مقایسه']
  ].forEach(([value,label]) => {
    const option=make('option','',label); option.value=value; filterSelect.append(option);
  });
  const searchInput = make('input', 'compare-search');
  searchInput.type='search'; searchInput.placeholder='جست‌وجوی مسیر یا نوع تغییر…'; searchInput.setAttribute('aria-label','جست‌وجوی تغییرات');
  const resultLimit = make('span','compare-limit','');
  compareToolbar.append(filterSelect,searchInput,resultLimit);
  const compareResults = make('div', 'compare-results');
  let allChanges = [];
  const statusNames = {
    unchanged:'بدون تغییر', localOnly:'تغییر فقط در لوکال', remoteOnly:'تغییر فقط در هاست',
    sameChange:'تغییر یکسان در هر دو سمت', conflict:'تعارض؛ دو سمت متفاوت شده‌اند',
    protected:'محافظت‌شده؛ نیازمند بررسی دستی', uncomparable:'غیرقابل‌مقایسه؛ hash در دسترس نیست',
    renameLocal:'تغییر نام فقط در لوکال', renameRemote:'تغییر نام فقط در هاست',
    renameBothSame:'تغییر نام یکسان در هر دو سمت', renameConflict:'تعارض در تغییر نام'
  };
  const changeNames = {
    addLocal:'افزودن محلی', addRemote:'افزودن در هاست', addBothSame:'افزودن یکسان',
    addBothDifferent:'افزودن متفاوت', modifyLocal:'ویرایش محلی', modifyRemote:'ویرایش هاست',
    modifyBothSame:'ویرایش یکسان', modifyBothDifferent:'ویرایش متعارض',
    deleteLocal:'حذف در لوکال', deleteRemote:'حذف در هاست', deleteBoth:'حذف در هر دو سمت',
    deleteLocalModifyRemote:'حذف محلی / ویرایش هاست', modifyLocalDeleteRemote:'ویرایش محلی / حذف هاست'
  };
  const displayName = item => item.changeType === 'rename'
    ? (statusNames[item.status] || item.status)
    : (changeNames[item.changeType] || statusNames[item.status] || item.status);
  const matchesFilter = (item, filter) => {
    if(filter==='all') return true;
    if(filter==='conflict') return item.status==='conflict' || item.status==='renameConflict';
    if(filter==='protected') return item.status==='protected';
    if(filter==='uncomparable') return item.status==='uncomparable';
    if(filter==='rename') return item.changeType==='rename' || String(item.status).startsWith('rename');
    return String(item.changeType || '').startsWith(filter);
  };
  const describeEntry = entry => {
    const panel=make('div','compare-side');
    if(!entry){ panel.append(make('span','compare-missing','این مسیر در این نسخه وجود ندارد.')); return panel; }
    panel.append(make('span','compare-side-state',entry.disposition==='protected'?'محافظت‌شده':'قابل مدیریت'));
    [
      ['حجم',entry.size==null?'—':Number(entry.size).toLocaleString('fa-IR')+' بایت'],
      ['آخرین تغییر',entry.mtimeMs==null?'—':new Date(entry.mtimeMs).toLocaleString('fa-IR')],
      ['SHA-256',entry.sha256||'در دسترس نیست']
    ].forEach(([label,value])=>{
      const line=make('div','compare-meta-line');
      line.append(make('span','compare-meta-label',label),make('code','compare-meta-value',String(value)));
      panel.append(line);
    });
    return panel;
  };
  const renderFilteredChanges = () => {
    const filter=filterSelect.value, query=searchInput.value.trim().toLocaleLowerCase();
    const filtered=allChanges.filter(item=>{
      if(!matchesFilter(item,filter)) return false;
      if(!query) return true;
      const searchable=[item.path,item.oldPath,item.newPathLocal,item.newPathRemote,item.changeType,item.status,displayName(item)].filter(Boolean).join(' ').toLocaleLowerCase();
      return searchable.includes(query);
    });
    compareResults.replaceChildren();
    filtered.slice(0,500).forEach(item=>{
      const card=make('article','compare-card');
      const heading=make('div','compare-row');
      const pathText=item.changeType==='rename'
        ? item.oldPath+' ← لوکال: '+(item.newPathLocal||'—')+' | هاست: '+(item.newPathRemote||'—')
        : (item.path||'مسیر نامشخص');
      heading.append(make('strong','compare-path',pathText));
      heading.append(make('span','compare-status',displayName(item)+' · '+(statusNames[item.status]||item.status)));
      const details=make('details','compare-detail');
      const summary=make('summary','','جزئیات و مقایسه نسخه‌ها');
      const columns=make('div','compare-detail-grid');
      [['baseline',item.baseline],['لوکال',item.local],['هاست',item.remote]].forEach(([label,entry])=>{
        const column=make('section','compare-detail-column');
        column.append(make('strong','',label),describeEntry(entry));
        columns.append(column);
      });
      details.append(summary,columns);
      card.append(heading,details);
      compareResults.append(card);
    });
    resultLimit.textContent=filtered.length>500
      ? 'نمایش ۵۰۰ مورد از '+filtered.length+' نتیجه؛ برای محدودکردن از فیلتر یا جست‌وجو استفاده کن.'
      : filtered.length+' مورد';
    if(!filtered.length) compareResults.append(make('p','muted','موردی با این فیلتر یا عبارت پیدا نشد.'));
  };
  filterSelect.addEventListener('change',renderFilteredChanges);
  searchInput.addEventListener('input',renderFilteredChanges);
  baselineButton.addEventListener('click', async () => {
    if (!window.confirm('baseline مشترک فقط در صورت یکسان بودن کامل فایل‌های قابل مدیریت دو سمت ثبت می‌شود. این baseline مبنای تشخیص تغییرات آینده خواهد بود. ادامه می‌دهی؟')) return;
    baselineButton.disabled = true;
    compareStatus.textContent = 'در حال بررسی یکسان بودن manifestهای لوکال و هاست…';
    try {
      const result = await window.desktopSync.establishBaseline(profile.id);
      compareStatus.textContent = 'baseline مشترک ثبت شد: ' + result.files + ' فایل | ' + new Date(result.createdAt).toLocaleString('fa-IR');
      baselineButton.disabled = true;
    } catch (error) {
      compareStatus.textContent = error.message || 'ثبت baseline انجام نشد.';
      baselineButton.disabled = false;
    }
  });
  verifyBaselineButton.addEventListener('click', async () => {
    if (!window.confirm('هر دو سمت سایت دوباره اسکن می‌شوند. فقط در صورت تطابق کامل SHA-256 فایل‌های قابل مدیریت، baseline جدید ثبت خواهد شد. baseline قبلی نیز به‌عنوان نسخه قبلی نگهداری می‌شود. ادامه می‌دهی؟')) return;
    verifyBaselineButton.disabled = true;
    compareStatus.textContent = 'در حال اسکن مجدد هر دو سمت و راستی‌آزمایی SHA-256…';
    try {
      const result = await window.desktopSync.verifyAndAdvanceBaseline(profile.id);
      compareStatus.textContent = 'راستی‌آزمایی موفق و baseline ثبت شد: ' +
        result.files + ' فایل قابل مدیریت، ' + result.protected + ' مسیر محافظت‌شده · ' +
        new Date(result.verifiedAt).toLocaleString('fa-IR');
      baselineButton.disabled = true;
    } catch (error) {
      compareStatus.textContent = error.message || 'راستی‌آزمایی انتقال ناموفق بود؛ baseline تغییر نکرد.';
    } finally {
      verifyBaselineButton.disabled = false;
    }
  });
  compareButton.addEventListener('click', async () => {
    compareButton.disabled = true;
    invalidateTransferPlan();
    compareStatus.textContent = 'در حال مقایسه تغییرات هر دو سمت با baseline مشترک…';
    compareResults.replaceChildren();
    try {
      const result = await window.desktopSync.compareThreeWay(profile.id);
      if (result.status === 'baseline-missing') {
        compareStatus.textContent = result.message;
        return;
      }
      const c = result.counts;
      compareStatus.textContent = 'مقایسه ' + new Date(result.comparedAt).toLocaleString('fa-IR') +
        ' | بدون تغییر: ' + c.unchanged + ' | افزودن: ' + (c.addLocal+c.addRemote+c.addBothSame+c.addBothDifferent) +
        ' | ویرایش: ' + (c.modifyLocal+c.modifyRemote+c.modifyBothSame+c.modifyBothDifferent) +
        ' | حذف: ' + (c.deleteLocal+c.deleteRemote+c.deleteBoth) +
        ' | تغییر نام: ' + (c.renameLocal+c.renameRemote+c.renameBothSame+c.renameConflict) +
        ' | تعارض: ' + c.conflict + ' | محافظت‌شده: ' + c.protected + ' | غیرقابل‌مقایسه: ' + c.uncomparable;
      allChanges = result.changes;
      filterSelect.value='all'; searchInput.value='';
      renderFilteredChanges();
    } catch (error) {
      compareStatus.textContent = error.message || 'مقایسه انجام نشد.';
    } finally { compareButton.disabled = false; }
  });
  const planButton = make('button','secondary-button','ساخت طرح انتقال (Dry-run)');
  planButton.type='button';
  const planStatus = make('p','scan-status','طرح انتقال فقط پیشنهاد عملیات را محاسبه می‌کند؛ در این مرحله هیچ فایلی جابه‌جا یا حذف نمی‌شود.');
  const planResults = make('div','transfer-plan-results');
  let currentTransferPlan = null;
  invalidateTransferPlan = () => {
    currentTransferPlan = null;
    planResults.replaceChildren();
    planStatus.textContent = 'Manifest تغییر کرده؛ طرح قبلی و هر تأیید موقت آن دیگر معتبر نیست. برای ساخت طرح جدید، Dry-run را دوباره اجرا کن.';
  };
  const operationNames = {
    upload:'ارسال فایل به هاست',download:'دریافت فایل از هاست',
    'delete-remote':'حذف پیشنهادی از هاست','delete-local':'حذف پیشنهادی از لوکال',
    'rename-remote':'تغییر نام پیشنهادی در هاست','rename-local':'تغییر نام پیشنهادی در لوکال'
  };
  planButton.addEventListener('click',async()=>{
    planButton.disabled=true; planButton.textContent='در حال ساخت طرح…';
    planStatus.textContent='در حال بازبینی مجدد manifestها و محاسبه عملیات پیشنهادی…';
    planResults.replaceChildren();
    try {
      const plan=await window.desktopSync.createTransferPlan(profile.id);
      const s=plan.summary;
      planStatus.textContent='DRY-RUN · '+plan.createdAt+' | کل تغییرات: '+s.totalChanges+
        ' | عملیات پیشنهادی: '+s.planned+' | Push: '+s.push+' | Pull: '+s.pull+
        ' | مخرب/نیازمند تأیید جداگانه: '+s.requiresSeparateApproval+' | ردشده/بدون اقدام: '+s.skipped+
        ' | اجرای واقعی: غیرفعال';
      currentTransferPlan = plan;
      const fingerprintLine = make('code','transfer-plan-fingerprint','شناسه طرح: '+plan.fingerprint);
      planResults.append(fingerprintLine);
      const destructiveSelection = new Set();
      const approvalInputs = [];
      plan.operations.forEach(op=>{
        const row=make('article','transfer-plan-row');
        const title=make('strong','',operationNames[op.action]||op.action);
        const paths=make('code','transfer-plan-path',op.fromPath
          ? op.fromPath+' → '+op.toPath
          : op.sourcePath);
        const meta=make('span','transfer-plan-meta',
          (op.direction==='push'?'Push':'Pull')+' · '+(op.size==null?'حجم نامشخص':op.size.toLocaleString('fa-IR')+' بایت')+
          (op.destructive?' · مخرب؛ تأیید جداگانه لازم':' · غیرمخرب'));
        const details=make('div','transfer-plan-hashes',
          'شناسه عملیات: '+op.id+' | مبدا SHA-256: '+(op.sourceHash||'ناموجود')+
          ' | hash مورد انتظار مقصد: '+(op.expectedTargetHash||'مقصد خالی'));
        row.append(title,paths,meta,details);
        if(op.destructive){
          const label=make('label','transfer-approval-choice');
          const input=make('input');
          input.type='checkbox';
          approvalInputs.push(input);
          input.addEventListener('change',()=>input.checked?destructiveSelection.add(op.id):destructiveSelection.delete(op.id));
          label.append(input,make('span','','این عملیات مخرب را برای مراحل بعد انتخاب می‌کنم'));
          row.append(label);
        }
        planResults.append(row);
      });
      const pushOps=plan.operations.filter(op=>op.direction==='push');
      const pushDestructive=pushOps.filter(op=>op.destructive);
      const pullOps=plan.operations.filter(op=>op.direction==='pull');
      const pullDestructive=pullOps.filter(op=>op.destructive);
      const pushButton=make('button','danger-button','اجرای Push روی هاست');
      pushButton.type='button';
      pushButton.disabled=pushOps.length===0 || pushDestructive.length>0;
      const pushStatus=make('p','transfer-approval-status',pushOps.length===0?'در این طرح عملیات Push وجود ندارد.':
        pushDestructive.length>0?'برای Push مخرب، ابتدا همه موارد مخرب Push را تأیید و Backup کن.':'Push فقط پس از تأیید نهایی در پنجره سیستم اجرا می‌شود.');
      pushButton.addEventListener('click',async()=>{
        if(!currentTransferPlan || currentTransferPlan.fingerprint!==plan.fingerprint){
          pushStatus.textContent='طرح دیگر معتبر نیست؛ دوباره Dry-run را اجرا کن.';
          pushButton.disabled=true;return;
        }
        pushButton.disabled=true;
        pushStatus.textContent='در حال بررسی مجدد طرح و اجرای امن Push…';
        try{
          const result=await window.desktopSync.executePush(profile.id,plan.fingerprint);
          if(result.status==='cancelled'){
            pushStatus.textContent='اجرای Push لغو شد؛ هیچ عملیاتی اجرا نشد.';
            pushButton.disabled=false;return;
          }
          if(result.status==='partial'){
            pushStatus.textContent='Push ناقص متوقف شد: '+result.completed+' از '+result.total+' عملیات انجام شد. عملیات بعدی اجرا نشد؛ وضعیت هاست را دوباره اسکن کن.';
            pushButton.textContent='Push متوقف شد؛ اسکن مجدد لازم است';
          }else{
            pushStatus.textContent='Push تکمیل شد: '+result.total+' عملیات · برای مشاهده وضعیت جدید، اسکن لوکال و ریموت را دوباره اجرا کن.';
            pushButton.textContent='Push تکمیل شد؛ اسکن مجدد لازم است';
          }
          currentTransferPlan=null;
        }catch(error){
          pushStatus.textContent=error.message||'Push کامل نشد؛ برای ادامه وضعیت هاست را دوباره اسکن کن.';
          pushButton.disabled=true;
          currentTransferPlan=null;
        }
      });
      const pullButton=make('button','danger-button','اجرای Pull و دریافت از هاست');
      pullButton.type='button';
      pullButton.disabled=pullOps.length===0||pullDestructive.length>0;
      const pullStatus=make('p','transfer-approval-status',pullOps.length===0?'در این طرح عملیات Pull وجود ندارد.':
        pullDestructive.length>0?'برای Pull مخرب، ابتدا همه موارد مخرب Pull را تأیید و از مقصد محلی Backup تهیه کن.':'Pull فقط پس از تأیید نهایی در پنجره سیستم اجرا می‌شود.');
      pullButton.addEventListener('click',async()=>{
        if(!currentTransferPlan||currentTransferPlan.fingerprint!==plan.fingerprint){
          pullStatus.textContent='طرح دیگر معتبر نیست؛ دوباره Dry-run را اجرا کن.';
          pullButton.disabled=true;return;
        }
        pullButton.disabled=true;
        pullStatus.textContent='در حال بررسی مجدد منبع ریموت، مقصد محلی و اجرای امن Pull…';
        try{
          const result=await window.desktopSync.executePull(profile.id,plan.fingerprint);
          if(result.status==='cancelled'){
            pullStatus.textContent='اجرای Pull لغو شد؛ هیچ فایلی تغییر نکرد.';
            pullButton.disabled=false;return;
          }
          if(result.status==='partial'){
            pullStatus.textContent='Pull ناقص متوقف شد: '+result.completed+' از '+result.total+' عملیات انجام شد. عملیات بعدی اجرا نشد؛ هر دو سمت را دوباره اسکن کن.';
            pullButton.textContent='Pull متوقف شد؛ اسکن مجدد لازم است';
          }else{
            pullStatus.textContent='Pull تکمیل شد: '+result.total+' عملیات · برای مشاهده وضعیت جدید، اسکن لوکال و ریموت را دوباره اجرا کن.';
            pullButton.textContent='Pull تکمیل شد؛ اسکن مجدد لازم است';
          }
          currentTransferPlan=null;
        }catch(error){
          pullStatus.textContent=error.message||'Pull کامل نشد؛ برای ادامه هر دو سمت را دوباره اسکن کن.';
          pullButton.disabled=true;
          currentTransferPlan=null;
        }
      });
      const destructiveOps=plan.operations.filter(op=>op.destructive);
      if(destructiveOps.length){
        const approvalButton=make('button','danger-button','تأیید مجزای عملیات مخرب انتخاب‌شده');
        approvalButton.type='button';
        const approvalStatus=make('p','transfer-approval-status','هیچ عملیات مخربی انتخاب نشده است. تأیید نهایی در پنجره جداگانه سیستم انجام می‌شود.');
        const backupButton=make('button','secondary-button','تهیه Backup از مقصدهای تأییدشده');
        backupButton.type='button';
        backupButton.disabled=true;
        const backupStatus=make('p','transfer-approval-status','ابتدا عملیات مخرب موردنظر را تأیید کن؛ سپس نسخه پشتیبان پیش از هر تغییر ساخته و hash آن بررسی می‌شود.');
        backupButton.addEventListener('click',async()=>{
          if(!currentTransferPlan || currentTransferPlan.fingerprint!==plan.fingerprint){
            backupStatus.textContent='طرح دیگر معتبر نیست؛ دوباره Dry-run را اجرا کن.';
            backupButton.disabled=true;
            return;
          }
          backupButton.disabled=true;
          backupStatus.textContent='در حال تهیه نسخه پشتیبان و بررسی SHA-256 فایل‌های مقصد…';
          try{
            const backup=await window.desktopSync.createBackup(profile.id,plan.fingerprint);
            backupStatus.textContent='Backup کامل شد: '+backup.itemCount+' فایل · نشست '+backup.sessionId+
              ' · manifest: '+backup.manifestPath+' · هیچ فایل اصلی تغییر نکرده است.';
            backupButton.textContent='Backup با موفقیت تکمیل شد';
            const approvedIds=[...destructiveSelection];
            const allPushApproved=pushDestructive.every(op=>approvedIds.includes(op.id));
            pushButton.disabled=!allPushApproved;
            pushStatus.textContent=allPushApproved?'تأیید و Backup همه عملیات مخرب Push کامل شد؛ برای اجرا روی دکمه Push بزن.':
              'Backup انجام شد، اما تمام عملیات مخرب Push تأیید نشده‌اند؛ Push غیرفعال می‌ماند.';
            const allPullApproved=pullDestructive.every(op=>approvedIds.includes(op.id));
            pullButton.disabled=pullOps.length===0||(pullDestructive.length>0&&!allPullApproved);
            pullStatus.textContent=pullOps.length===0?'در این طرح عملیات Pull وجود ندارد.':
              pullButton.disabled?'Backup انجام شد، اما همه عملیات مخرب Pull تأیید نشده‌اند.':
              'تأیید و Backup مقصدهای محلی Pull کامل شد؛ برای اجرا روی دکمه Pull بزن.';
          }catch(error){
            backupStatus.textContent=error.message||'تهیه Backup کامل نشد؛ عملیات انتقال اجرا نشده است.';
            backupButton.disabled=false;
          }
        });
        approvalButton.addEventListener('click',async()=>{
          const ids=[...destructiveSelection];
          if(!ids.length){approvalStatus.textContent='برای ادامه، حداقل یک عملیات مخرب را انتخاب کن.';return;}
          if(!currentTransferPlan || currentTransferPlan.fingerprint!==plan.fingerprint){approvalStatus.textContent='طرح دیگر معتبر نیست؛ دوباره Dry-run را اجرا کن.';return;}
          approvalButton.disabled=true;
          approvalStatus.textContent='در انتظار تأیید صریح در پنجره سیستم…';
          try{
            const receipt=await window.desktopSync.approveDestructiveOperations(profile.id,plan.fingerprint,ids);
            if(receipt.approved){
              approvalStatus.textContent='تأیید ثبت شد: '+receipt.approvedCount+' عملیات · اعتبار تا '+new Date(receipt.expiresAt).toLocaleTimeString('fa-IR')+
                ' · فقط ثبت تأیید؛ هیچ فایلی اجرا یا تغییر نکرده است.';
              approvalButton.textContent='تأیید ثبت شد (بدون اجرا)';
              approvalButton.disabled=true;
              approvalInputs.forEach(input=>{input.disabled=true;});
              backupButton.disabled=false;
              backupStatus.textContent='تأیید ثبت شد؛ اکنون می‌توانی از فایل‌های مقصد پیش از هر تغییر Backup بگیری.';
              const allPushApproved=pushDestructive.every(op=>ids.includes(op.id));
              if(!pushDestructive.length){pushButton.disabled=false;pushStatus.textContent='عملیات Push غیرمخرب آماده اجراست.';}
              else if(!allPushApproved){pushButton.disabled=true;pushStatus.textContent='برای اجرای Push، همه عملیات مخرب Push باید جداگانه تأیید شوند.';}
              const allPullApproved=pullDestructive.every(op=>ids.includes(op.id));
              if(!pullDestructive.length){pullButton.disabled=false;pullStatus.textContent='عملیات Pull غیرمخرب آماده اجراست.';}
              else if(!allPullApproved){pullButton.disabled=true;pullStatus.textContent='برای اجرای Pull، همه عملیات مخرب Pull باید جداگانه تأیید شوند و Backup محلی بگیرند.';}
              else{pullButton.disabled=true;pullStatus.textContent='تأیید Pull ثبت شد؛ ابتدا Backup کامل مقصدهای محلی را تهیه کن.';}
            }else{
              approvalStatus.textContent='تأیید لغو شد؛ هیچ تغییری انجام نشد.';
              approvalButton.disabled=false;
            }
          }catch(error){
            approvalStatus.textContent=error.message||'تأیید ثبت نشد.';
            approvalButton.disabled=false;
          }
        });
        planResults.append(approvalButton,approvalStatus,backupButton,backupStatus,pushButton,pushStatus,pullButton,pullStatus);
      }else{
        planResults.append(pushButton,pushStatus,pullButton,pullStatus);
      }
      if(plan.skipped.length){
        const skippedHeading=make('strong','transfer-skipped-heading','موارد خارج‌شده از طرح');
        planResults.append(skippedHeading);
        plan.skipped.slice(0,200).forEach(item=>{
          const row=make('p','transfer-skipped-row',(item.path||'بدون مسیر')+' · '+item.status+' · '+item.reason);
          planResults.append(row);
        });
        if(plan.skipped.length>200) planResults.append(make('p','muted','نمایش ۲۰۰ مورد از '+plan.skipped.length+' مورد خارج‌شده.'));
      }
      if(!plan.operations.length) planResults.append(make('p','muted','هیچ عملیات امن و قابل برنامه‌ریزی پیدا نشد.'));
    } catch(error) {
      planStatus.textContent=error.message||'ساخت طرح انتقال انجام نشد.';
    } finally { planButton.disabled=false; planButton.textContent='بازسازی طرح انتقال (Dry-run)'; }
  });
  baselineButton.disabled = profile.transport === 'sftp' && !profile.trustedHostFingerprint;
  compareArea.append(baselineButton, verifyBaselineButton, compareButton, planButton, compareStatus, compareToolbar, compareResults, planStatus, planResults);
  workspace.append(compareArea);


  const historyArea=make('section','scan-area operation-history');
  const historyHeader=make('div','operation-history-header');
  historyHeader.append(make('strong','','تاریخچه عملیات و گزارش خطا'));
  const backupPicker=make('select','history-backup-picker');backupPicker.append(new Option('انتخاب نشست Backup برای بازیابی',''));
  const backupRefresh=make('button','secondary-button','بارگذاری Backupها');backupRefresh.type='button';
  const rollbackButton=make('button','danger-button','بازیابی نشست انتخاب‌شده');rollbackButton.type='button';rollbackButton.disabled=true;
  const rollbackStatus=make('p','scan-status','بازیابی فقط برای نشست‌های جدید و فایل‌هایی که پس از عملیات تغییر نکرده‌اند فعال است.');
  const refreshBackups=async()=>{backupRefresh.disabled=true;rollbackStatus.textContent='در حال بررسی نشست‌های Backup…';try{const sessions=await window.desktopSync.listBackupSessions(profile.id);backupPicker.replaceChildren(new Option('انتخاب نشست Backup برای بازیابی',''));sessions.forEach(s=>{const o=new Option(new Date(s.createdAt).toLocaleString('fa-IR')+' · '+s.itemCount+' فایل · '+s.sessionId.slice(0,8),s.sessionId);if(s.status!=='complete'||!s.items.every(i=>i.restorable))o.disabled=true;backupPicker.append(o);});rollbackStatus.textContent=sessions.length+' نشست Backup پیدا شد؛ نشست‌های قدیمی یا عملیات rename قابل بازیابی نیستند.';}catch(e){rollbackStatus.textContent=e.message||'خواندن Backupها ناموفق بود.';}finally{backupRefresh.disabled=false;}};
  backupPicker.addEventListener('change',()=>{rollbackButton.disabled=!backupPicker.value;});backupRefresh.addEventListener('click',refreshBackups);
  rollbackButton.addEventListener('click',async()=>{rollbackButton.disabled=true;rollbackStatus.textContent='در حال بازیابی کنترل‌شده…';try{const r=await window.desktopSync.restoreBackup(profile.id,backupPicker.value);rollbackStatus.textContent=r.status==='cancelled'?'بازیابی لغو شد.':r.status==='partial'?'بازیابی ناقص متوقف شد؛ '+r.restored+' فایل برگردانده شد.':'بازیابی تکمیل شد: '+r.restored+' فایل.';await refreshBackups();}catch(e){rollbackStatus.textContent=e.message||'بازیابی ناموفق بود؛ وضعیت فایل‌ها را بررسی کن.';}finally{rollbackButton.disabled=!backupPicker.value;}});
  const rollbackTools=make('div','rollback-tools');rollbackTools.append(backupPicker,backupRefresh,rollbackButton,rollbackStatus);
  const historyRefresh=make('button','secondary-button','به‌روزرسانی تاریخچه');historyRefresh.type='button';
  const historyStatus=make('p','scan-status','سوابق این سایت فقط روی همین دستگاه ذخیره می‌شوند.');
  const historyList=make('div','operation-history-list');
  const renderHistory=async()=>{
    historyRefresh.disabled=true;historyStatus.textContent='در حال خواندن تاریخچه…';
    try{
      const entries=await window.desktopSync.getOperationHistory(profile.id);historyList.replaceChildren();
      if(!entries.length)historyList.append(make('p','muted','هنوز عملیاتی ثبت نشده است.'));
      entries.forEach(entry=>{
        const row=make('article','operation-history-row'),top=make('div','operation-history-top');
        top.append(make('strong','',entry.operation),make('span',entry.status==='success'?'history-success':'history-failed',entry.status==='success'?'موفق':'ناموفق'));
        row.append(top,make('p','muted',new Date(entry.startedAt).toLocaleString('fa-IR')+' · '+Number(entry.durationMs||0).toLocaleString('fa-IR')+' میلی‌ثانیه'));
        if(entry.summary&&Object.keys(entry.summary).length)row.append(make('p','history-summary',Object.entries(entry.summary).map(([k,v])=>k+': '+v).join(' · ')));
        if(entry.error)row.append(make('p','history-error',(entry.error.code||'ERROR')+' · '+(entry.error.message||'خطای نامشخص')));
        historyList.append(row);
      });
      historyStatus.textContent=entries.length+' رویداد اخیر؛ حداکثر ۱۰۰ مورد نمایش داده می‌شود.';
    }catch(error){historyStatus.textContent=error.message||'خواندن تاریخچه ناموفق بود.';}
    finally{historyRefresh.disabled=false;}
  };
  historyRefresh.addEventListener('click',renderHistory);
  historyHeader.append(historyRefresh);historyArea.append(historyHeader,rollbackTools,historyStatus,historyList);refreshBackups();workspace.append(historyArea);renderHistory();

  const next = make('div', 'stage-notice');
  next.append(make('strong', '', 'مرحله ۱۱: فیلتر و بررسی جزئیات تغییرات'));
  next.append(make('p', '', 'با فیلتر و جست‌وجو تغییرات را پیدا کن و جزئیات baseline، لوکال و هاست را کنار هم ببین. این صفحه فقط‌خواندنی است.'));
  workspace.append(next);
}

function render() {
  renderTabs();
  renderWorkspace();
}

function openNewProfile() {
  form.reset();
  $('#profile-id').value = '';
  $('#dialog-title').textContent = 'افزودن سایت';
  $('#profile-port').value = '22';
  $('#profile-transport').value = 'sftp';
  $('#profile-password').value = '';
  $('#exclude-patterns').value = '';
  $('#protected-patterns').value = '';
  $('#clear-credential').checked = false;
  $('#clear-credential').disabled = true;
  showError('');
  dialog.showModal();
}

function openEditProfile(profile) {
  form.reset();
  $('#profile-id').value = profile.id;
  $('#dialog-title').textContent = 'ویرایش تنظیمات سایت';
  $('#profile-name').value = profile.name;
  $('#profile-local-root').value = profile.localRoot;
  $('#profile-public-url').value = profile.publicUrl || '';
  $('#profile-transport').value = profile.transport;
  $('#profile-port').value = String(profile.port);
  $('#profile-host').value = profile.remoteHost || '';
  $('#profile-remote-root').value = profile.remoteRoot || '';
  $('#profile-username').value = profile.username || '';
  $('#profile-password').value = '';
  $('#exclude-patterns').value = (profile.excludePatterns || []).join('\n');
  $('#protected-patterns').value = (profile.protectedPatterns || []).join('\n');
  $('#clear-credential').checked = false;
  $('#clear-credential').disabled = !profile.hasCredential;
  showError('');
  dialog.showModal();
}

async function loadProfiles() {
  profiles = await window.desktopSync.listProfiles();
  if (!profiles.some(item => item.id === activeId)) activeId = profiles[0]?.id || null;
  render();
}

async function removeProfile(profile) {
  if (!window.confirm(`پروفایل «${profile.name}» حذف شود؟ فایل‌های سایت روی کامپیوتر و هاست حذف نخواهند شد.`)) return;
  try {
    await window.desktopSync.deleteProfile(profile.id);
    await loadProfiles();
  } catch (error) {
    window.alert(error.message || 'حذف پروفایل انجام نشد.');
  }
}

$('#add-site-button').addEventListener('click', openNewProfile);
$('#empty-add-button').addEventListener('click', openNewProfile);
$('#settings-button').addEventListener('click', async () => {
  if (!window.confirm('رمزهای ذخیره‌شده همه سایت‌ها با backend امن فعلی سیستم‌عامل دوباره رمزگذاری شوند؟')) return;
  try {
    const result = await window.desktopSync.rotateCredentials();
    window.alert(result.count ? `رمزهای ${result.count} سایت بازرمزگذاری شدند.` : 'رمز ذخیره‌شده‌ای برای بازرمزگذاری وجود ندارد.');
    await loadProfiles();
  } catch (error) {
    window.alert(error.message || 'بازرمزگذاری رمزها انجام نشد.');
  }
});
$('#close-dialog').addEventListener('click', () => dialog.close());
$('#cancel-dialog').addEventListener('click', () => dialog.close());
$('#clear-credential').addEventListener('change', event => {
  if (event.target.checked) $('#profile-password').value = '';
});
$('#profile-password').addEventListener('input', () => {
  if ($('#profile-password').value) $('#clear-credential').checked = false;
});

$('#choose-folder').addEventListener('click', async () => {
  try {
    const selected = await window.desktopSync.chooseLocalFolder();
    if (selected) $('#profile-local-root').value = selected;
  } catch (error) {
    showError(error.message || 'انتخاب پوشه انجام نشد.');
  }
});

$('#profile-transport').addEventListener('change', () => {
  const defaults = { sftp: 22, ftps: 21 };
  $('#profile-port').value = String(defaults[$('#profile-transport').value]);
});

form.addEventListener('submit', async event => {
  event.preventDefault();
  showError('');
  const payload = {
    id: fieldValue('#profile-id'),
    name: fieldValue('#profile-name'),
    localRoot: fieldValue('#profile-local-root'),
    publicUrl: fieldValue('#profile-public-url'),
    transport: $('#profile-transport').value,
    port: fieldValue('#profile-port'),
    remoteHost: fieldValue('#profile-host'),
    remoteRoot: fieldValue('#profile-remote-root'),
    username: fieldValue('#profile-username'),
    password: $('#profile-password').value,
    clearCredential: $('#clear-credential').checked,
    excludePatterns: $('#exclude-patterns').value.split(/\r?\n/).map(value => value.trim()).filter(Boolean),
    protectedPatterns: $('#protected-patterns').value.split(/\r?\n/).map(value => value.trim()).filter(Boolean)
  };
  try {
    const saved = await window.desktopSync.saveProfile(payload);
    activeId = saved.id;
    dialog.close();
    await loadProfiles();
  } catch (error) {
    showError(error.message || 'ذخیره تنظیمات انجام نشد.');
  }
});

async function init() {
  try {
    $('#version').textContent = await window.desktopSync.getVersion();
    await loadProfiles();
  } catch (error) {
    showError(error.message || 'بارگذاری برنامه انجام نشد.');
  }
}

init();
