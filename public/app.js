'use strict';
const $ = id => document.getElementById(id);
const queue = [];
const MAX = 100 * 1024 * 1024;
const allowed = new Set('xlsx xls csv txt pdf docx doc zip png jpg jpeg webp json'.split(' '));
let running = false, logBusy = false;
const statusLabels = {queued:'Antrean',uploading:'Uploading',saving:'Parsing / saving',success:'Berhasil',partial:'Parse sebagian',parsefailed:'Parse gagal',failed:'Upload gagal'};
const statusColors = {queued:'secondary',uploading:'primary',saving:'info',success:'success',partial:'warning',parsefailed:'danger',failed:'danger'};
const bytes = n => n < 1024 ? `${n} B` : n < 1048576 ? `${(n/1024).toFixed(1)} KB` : `${(n/1048576).toFixed(2)} MB`;
function makeId(){return Array.from(crypto.getRandomValues(new Uint8Array(16)), x=>x.toString(16).padStart(2,'0')).join('');}
function addFiles(files){
  for(const file of files){
    const ext=file.name.split('.').pop().toLowerCase();
    const invalid = file.size>MAX ? 'Ukuran melebihi 100 MB' : !file.name.includes('.') || !allowed.has(ext) ? 'Ekstensi tidak didukung' : '';
    const item={id:makeId(),file,progress:0,state:invalid?'failed':'queued',note:invalid||'Menunggu upload',invalid:!!invalid};
    queue.push(item); createRow(item);
    if(invalid) reportClientRejection(item);
  }
  updateSummary();
}
function createRow(item){
  if(queue.length===1) $('rows').replaceChildren();
  const tr=document.createElement('tr');
  const name=document.createElement('td');name.className='file-name fw-semibold';name.textContent=item.file.name;
  const size=document.createElement('td');size.textContent=bytes(item.file.size);
  const p=document.createElement('td');p.className='file-progress';
  const bar=document.createElement('div');bar.className='progress';bar.setAttribute('role','progressbar');bar.setAttribute('aria-label',item.file.name);bar.setAttribute('aria-valuemin','0');bar.setAttribute('aria-valuemax','100');
  const fill=document.createElement('div');fill.className='progress-bar';bar.append(fill);
  const pct=document.createElement('span');pct.className='small text-secondary';p.append(bar,pct);
  const s=document.createElement('td');const badge=document.createElement('span');s.append(badge);
  const note=document.createElement('td');note.className='note text-secondary';
  tr.append(name,size,p,s,note);$('rows').append(tr);item.ui={bar,fill,pct,badge,note}; updateRow(item);
}
function updateRow(item){const {bar,fill,pct,badge,note}=item.ui;fill.style.width=item.progress+'%';fill.className='progress-bar'+(item.state==='success'?' bg-success':item.state==='failed'?' bg-danger':'');bar.setAttribute('aria-valuenow',item.progress);pct.textContent=item.progress+'%';badge.className='badge text-bg-'+statusColors[item.state];badge.textContent=statusLabels[item.state];note.textContent=item.note;}
function updateSummary(){
 const good=queue.filter(x=>x.state==='success').length, bad=queue.filter(x=>['failed','parsefailed','partial'].includes(x.state)).length, pending=queue.filter(x=>x.state==='queued').length;
 $('total').textContent=queue.length;$('success').textContent=good;$('failed').textContent=bad;$('pending').textContent=pending;
 const eligible=queue.filter(x=>!x.invalid), weight=eligible.reduce((a,x)=>a+Math.max(1,x.file.size),0);
 const pct=weight?Math.round(eligible.reduce((a,x)=>a+Math.max(1,x.file.size)*x.progress,0)/weight):0;
 $('overall').style.width=pct+'%';$('overall').parentElement.setAttribute('aria-valuenow',pct);$('overallText').textContent=pct+'% transfer';
 const results=queue.map(x=>x.parse).filter(Boolean); for(const key of ['total','success','failed']) $('row'+key).textContent=results.reduce((n,x)=>n+x[key],0).toLocaleString('id-ID');
 $('status').textContent=running?'Upload berjalan. File diproses satu per satu.':queue.length?`${good} berhasil · ${bad} gagal · ${pending} menunggu`:'Belum ada file yang dipilih.';
 $('start').disabled=running||!pending;$('resync').disabled=running||!queue.some(x=>x.result?.attempt&&x.parse?.complete!==false);$('retry').disabled=running||!queue.some(x=>(x.state==='failed'||(x.state==='parsefailed'&&x.parse?.complete===false))&&!x.invalid);$('clear').disabled=running||!queue.length;
}
function setItem(item,state,progress,note){Object.assign(item,{state,progress,note});updateRow(item);updateSummary();}
async function reportClientRejection(item){try{const response=await fetch('api.php?action=reject',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:item.id,name:item.file.name,size:item.file.size,reason:item.note})});if(!response.ok)throw Error();}catch{item.note+=' · gagal mencatat log penolakan';updateRow(item);}finally{refreshLog();}}
function paintParsing(item,stage){
 const p=item.parse||{}, n=p.total||0, expected=p.expected, known=Number.isFinite(expected), pct=known&&expected>0?Math.min(100,Math.round(n/expected*100)):stage==='done'&&p.complete?100:0;
 const bar=$('parseBar');bar.style.width=(stage==='reading'&&!known?100:pct)+'%';bar.className='progress-bar '+(stage==='reading'&&!known?'progress-bar-striped progress-bar-animated bg-primary':p.complete===false&&stage==='done'?'bg-danger':'bg-success');
 if(stage==='reading'&&!known) bar.parentElement.removeAttribute('aria-valuenow');else bar.parentElement.setAttribute('aria-valuenow',pct);
 $('parseText').textContent=stage==='reading'&&!known?'Menghitung row…':p.status==='SKIPPED'?'Dilewati':pct+'%';
 $('parseDetail').textContent=`${item.file.name} · ${n.toLocaleString('id-ID')}/${known?expected.toLocaleString('id-ID'):'?'} row · ${(p.success||0).toLocaleString('id-ID')} berhasil · ${(p.failed||0).toLocaleString('id-ID')} gagal${stage==='done'&&p.reason?' · '+p.reason:''}`;
 const stages=['upload','stored','reading','parsing','done']; const fatal=stage==='done'&&p.complete===false; const at=fatal?(item.lastStage??2):stages.indexOf(stage); if(stage!=='done') item.lastStage=at; for(const el of $('stages').children){const i=stages.indexOf(el.dataset.stage);el.classList.toggle('active',!fatal&&i===at);el.classList.toggle('done',i<at);el.classList.toggle('stage-error',fatal&&i===at);}
}
function upload(item){return new Promise(resolve=>{
 const xhr=new XMLHttpRequest();const form=new FormData();form.append('id',item.id);form.append('file',item.file,item.file.name);
 let offset=0, pending='', final=null, stored=false, protocolError=false;
 item.parse=null;item.result=null;paintParsing(item,'upload');setItem(item,'uploading',0,'Mengirim file ke server');xhr.open('POST','api.php?action=upload');xhr.timeout=600000;
 function consume(last=false){
   const all=xhr.responseText;pending+=all.slice(offset);offset=all.length;const lines=pending.split('\n');pending=lines.pop();if(last&&pending.trim()){lines.push(pending);pending='';}
   for(const line of lines){if(!line.trim())continue;let e;try{e=JSON.parse(line);}catch{protocolError=true;continue;}
     if(e.type==='stored'){stored=true;setItem(item,'saving',100,'File tersimpan; memulai pembacaan');paintParsing(item,'stored');}
     else if(e.type==='progress'){item.parse=e;paintParsing(item,e.stage);setItem(item,'saving',100,`${e.total} row diproses · ${e.success} berhasil · ${e.failed} gagal`);}
     else if(e.type==='done'){final=e;}else if(e.ok===false){final=e;}
   }
 }
 xhr.upload.onprogress=e=>{if(e.lengthComputable){const p=Math.min(100,Math.round(e.loaded/e.total*100));setItem(item,p===100?'saving':'uploading',p,p===100?'File terkirim; menunggu server':'Mengirim file ke server');}};
 xhr.upload.onload=()=>setItem(item,'saving',100,'File terkirim; menunggu penyimpanan dan parsing');
 xhr.onprogress=()=>consume();
 xhr.onload=()=>{consume(true);if(!protocolError&&xhr.status>=200&&xhr.status<300&&final?.ok===true){item.parse=final.parse;item.result=final.parse?.attempt?final.parse:null;const p=item.parse;const state=p?.status==='PARTIAL'?'partial':['FAILED','EMPTY'].includes(p?.status)?'parsefailed':'success';paintParsing(item,'done');const dbNote=dbNoteText(p?.db);setItem(item,state,100,(p?.status==='SKIPPED'?'File tersimpan · Parsing dilewati':p?`File tersimpan · ${p.status} · ${p.total} row · ${p.success} sukses · ${p.failed} gagal${p.reason?' · '+p.reason:''}`:final.message)+(dbNote?' · '+dbNote:''));}
 else{setItem(item,'failed',item.progress,final?.message||(stored?'File tersimpan; hasil parsing belum terkonfirmasi.':'HTTP '+xhr.status+': respons server tidak valid'));}resolve();};
 xhr.onerror=()=>{setItem(item,'failed',item.progress,'Koneksi terputus; status server belum pasti. Ulangi untuk konfirmasi.');resolve();};
 xhr.ontimeout=()=>{setItem(item,'failed',item.progress,'Timeout; status server belum pasti. Ulangi untuk konfirmasi.');resolve();};
 xhr.send(form);
});}
let resultKind='success', resultVersion=0, resultsAbort=null, resultPage=1, resultPageSize=25, resultPageCount=0;
function textNode(tag,value,className=''){const el=document.createElement(tag);el.textContent=value??'';if(className)el.className=className;return el;}
function syncResultFiles(){const select=$('resultFile'),old=select.value;select.replaceChildren(new Option('Semua file','all'));for(const item of queue.filter(x=>x.result))select.add(new Option(item.file.name,item.id));if([...select.options].some(x=>x.value===old))select.value=old;}
function resultGroup(item,row,groups){
 const key=item.id+'\u0000'+row.sheet;let g=groups.get(key);if(g)return g;
 const section=document.createElement('section');section.className='result-group';section.append(textNode('h3',`${item.file.name} / ${row.sheet}`));
 const table=document.createElement('table');table.className='table result-table table-hover';const head=table.createTHead().insertRow();
 for(const v of ['Row','Status',...(resultKind==='failed'?['Alasan']:[]),...row.headers])head.append(textNode('th',String(v??'')));
 const body=table.createTBody();section.append(table);$('resultTables').append(section);g={head,body,width:row.headers.length};groups.set(key,g);return g;
}
function rowElement(row,g,kind){
 const width=Math.max(row.headers.length,row.values.length);while(g.width<width){g.width++;g.head.append(textNode('th',`Extra column ${g.width}`));}
 const tr=document.createElement('tr');tr.append(textNode('td',row.row));const status=textNode('td','');status.append(textNode('span',kind==='success'?'SUCCESS':'FAILED','badge text-bg-'+(kind==='success'?'success':'danger')));tr.append(status);if(kind==='failed')tr.append(textNode('td',row.reason,'reason text-danger'));
 for(let i=0;i<width;i++){const v=row.values[i];tr.append(textNode('td',v===null||v===undefined?'—':typeof v==='object'?JSON.stringify(v):String(v),v===null||v===undefined?'empty':''));}return tr;
}
// Map a global page onto local file ranges, including pages spanning multiple files.
function resultSlices(items,kind,offset,limit){
 const slices=[];let remaining=limit;
 for(const item of items){const count=item.result[kind];if(offset>=count){offset-=count;continue;}const take=Math.min(remaining,count-offset);if(take>0)slices.push({item,offset,limit:take});remaining-=take;offset=0;if(!remaining)break;}
 return slices;
}
function renderPagination(total,busy=false){
 resultPageCount=Math.ceil(total/resultPageSize);const pages=resultPageCount, current=resultPage;
 $('resultPageInfo').textContent=pages?`Halaman ${current.toLocaleString('id-ID')} dari ${pages.toLocaleString('id-ID')}`:'Halaman 0 dari 0';
 const list=$('resultPages');list.replaceChildren();
 function button(label,page,disabled=false,active=false){const li=document.createElement('li');li.className='page-item'+(disabled||busy?' disabled':'')+(active?' active':'');const b=textNode('button',label,'page-link');b.type='button';b.disabled=disabled||busy||active;if(active)b.setAttribute('aria-current','page');b.onclick=()=>{resultPage=page;loadResults();};li.append(b);list.append(li);}
 button('«',1,!pages||current===1);button('‹',current-1,!pages||current===1);
 const visible=[...new Set([1,...Array.from({length:5},(_,i)=>current+i-2).filter(x=>x>=1&&x<=pages),pages])].filter(x=>x>=1&&x<=pages).sort((a,b)=>a-b);
 let previous=0;for(const n of visible){if(previous&&n-previous>1){const li=textNode('li','','page-item disabled');li.append(textNode('span','…','page-link'));list.append(li);}button(String(n),n,false,n===current);previous=n;}
 button('›',current+1,!pages||current>=pages);button('»',pages,!pages||current>=pages);
 $('resultPageInput').max=Math.max(1,pages);$('resultPageInput').value=current;$('resultPageInput').disabled=busy||!pages;$('resultGo').disabled=busy||!pages;
}
async function loadResults(){
 const version=++resultVersion;if(resultsAbort)resultsAbort.abort();resultsAbort=new AbortController();const signal=resultsAbort.signal;
 const kind=resultKind, filter=$('resultFile').value;const items=queue.filter(x=>x.result&&(filter==='all'||x.id===filter));
 for(const k of ['success','failed'])$('result'+k[0].toUpperCase()+k.slice(1)).textContent=items.reduce((n,x)=>n+x.result[k],0).toLocaleString('id-ID');
 const total=items.reduce((n,x)=>n+x.result[kind],0);resultPage=Math.max(1,Math.min(resultPage,Math.ceil(total/resultPageSize)));const offset=(resultPage-1)*resultPageSize;
 $('resultTables').replaceChildren();$('resultTables').scrollLeft=0;let shown=0;const groups=new Map();renderPagination(total,true);
 if(!total){$('resultStatus').textContent=items.length?'0 row untuk tab ini.':'Belum ada hasil parsing.';$('resultTables').append(textNode('p','Tidak ada data untuk ditampilkan.','text-secondary text-center py-4 mb-0'));renderPagination(total);return;}
 $('resultStatus').textContent='Memuat halaman '+resultPage+'…';
 try{for(const slice of resultSlices(items,kind,offset,resultPageSize)){
   const {item}=slice;const params=new URLSearchParams({action:'results',id:item.id,attempt:item.result.attempt,kind,offset:String(slice.offset),limit:String(slice.limit)});
   const r=await fetch('api.php?'+params,{signal,cache:'no-store'});if(!r.ok)throw Error('HTTP '+r.status);const d=await r.json();if(!d.ok)throw Error(d.message||'Hasil tidak dapat dibaca');if(version!==resultVersion)return;
   if(d.rows.length!==slice.limit||d.offset!==slice.offset||d.count!==item.result[kind])throw Error('Jumlah hasil tidak cocok. Pastikan api.php sudah versi V6.');
   for(const row of d.rows){const g=resultGroup(item,row,groups);g.body.append(rowElement(row,g,kind));shown++;}
 }
 if(version===resultVersion){if(shown!==Math.min(resultPageSize,total-offset))throw Error('Jumlah hasil tidak cocok');$('resultStatus').textContent=`Menampilkan ${(offset+1).toLocaleString('id-ID')}–${(offset+shown).toLocaleString('id-ID')} dari ${total.toLocaleString('id-ID')} row.`;}
 }catch(e){if(version===resultVersion&&!signal.aborted){$('resultTables').replaceChildren(textNode('p','Data tidak dapat dimuat. Klik Refresh hasil.','text-danger text-center py-4 mb-0'));$('resultStatus').textContent=`Gagal memuat halaman: ${e.message}`;}}
 finally{if(version===resultVersion)renderPagination(total);}
}
function selectResult(kind){resultKind=kind;resultPage=1;for(const k of ['Success','Failed']){const active=k.toLowerCase()===kind;const el=$('tab'+k);el.classList.toggle('active',active);el.setAttribute('aria-selected',active);}$('resultBody').setAttribute('aria-labelledby',kind==='success'?'tabSuccess':'tabFailed');loadResults();}
$('tabSuccess').onclick=()=>selectResult('success');$('tabFailed').onclick=()=>selectResult('failed');$('resultFile').onchange=()=>{resultPage=1;loadResults();};$('reloadResults').onclick=loadResults;
$('resultPageSize').onchange=()=>{resultPageSize=Number($('resultPageSize').value);resultPage=1;loadResults();};
$('resultJump').onsubmit=e=>{e.preventDefault();const n=Number($('resultPageInput').value);if(Number.isInteger(n)&&n>=1&&n<=resultPageCount){resultPage=n;loadResults();}};
renderPagination(0);
async function start(){if(running)return;running=true;updateSummary();try{let item;while((item=queue.find(x=>x.state==='queued'))){await upload(item);syncResultFiles();loadResults();await refreshLog();}}finally{running=false;updateSummary();refreshLog();}}
async function refreshLog(){if(logBusy)return;logBusy=true;try{const res=await fetch('api.php?action=logs',{cache:'no-store'});if(!res.ok)throw Error('HTTP '+res.status);const data=await res.json();if(!data.ok)throw Error(data.message);$('log').textContent=data.log||'Belum ada aktivitas upload.';$('log').scrollTop=$('log').scrollHeight;$('logStatus').textContent='Terakhir diperbarui: '+new Date().toLocaleTimeString('id-ID');}catch(e){$('logStatus').textContent='Log tidak dapat dimuat: '+e.message;}finally{logBusy=false;}}
$('choose').onclick=e=>{e.stopPropagation();$('files').click();};$('drop').onclick=e=>{if(e.target!==$('files'))$('files').click();};$('drop').onkeydown=e=>{if(e.target===$('drop')&&(e.key==='Enter'||e.key===' ')){e.preventDefault();$('files').click();}};
$('files').onchange=e=>{addFiles(e.target.files);e.target.value='';};
for(const event of ['dragenter','dragover'])$('drop').addEventListener(event,e=>{e.preventDefault();$('drop').classList.add('drag');});for(const event of ['dragleave','drop'])$('drop').addEventListener(event,e=>{e.preventDefault();$('drop').classList.remove('drag');});$('drop').addEventListener('drop',e=>addFiles(e.dataTransfer.files));
$('start').onclick=start;$('retry').onclick=()=>{for(const item of queue)if((item.state==='failed'||(item.state==='parsefailed'&&item.parse?.complete===false))&&!item.invalid)setItem(item,'queued',0,'Menunggu retry');start();};
$('resync').onclick=async()=>{if(running)return;const items=queue.filter(x=>x.result?.attempt&&x.parse?.complete!==false);if(!items.length)return;const button=$('resync');button.disabled=true;const label=button.textContent;let ok=0;for(const item of items){button.textContent=`Sinkron ${queue.indexOf(item)+1}/${items.length}…`;if(await resyncItem(item))ok++;}button.textContent=label;await refreshDbHealth();$('status').textContent=ok===items.length?`Sinkron MySQL selesai untuk ${ok} file.`:`Sinkron MySQL: ${ok} dari ${items.length} file berhasil.`;updateSummary();};
$('clear').onclick=()=>{if(running)return;queue.length=0;resultPage=1;syncResultFiles();loadResults();$('parseBar').style.width='0%';$('parseBar').className='progress-bar bg-success';$('parseBar').parentElement.setAttribute('aria-valuenow',0);$('parseText').textContent='0%';$('parseDetail').textContent='Menunggu upload file.';for(const e of $('stages').children)e.classList.remove('active','done','stage-error');$('rows').innerHTML='<tr><td colspan="5" class="text-center text-secondary py-4">Belum ada file.</td></tr>';updateSummary();};$('refresh').onclick=refreshLog;
refreshLog();setInterval(refreshLog,5000);
// MySQL health is cached server-side (10 s), so polling every 20 s keeps the UI fresh
// without opening one database connection per dashboard tab per 5 seconds.
setInterval(refreshDbHealth,20000);
document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible')refreshDbHealth();});

function dbNoteText(db){
  if(!db) return '';
  if(db.skipped) return 'MySQL: '+db.message;
  if(db.ok===true) return `MySQL: ${Number(db.rows||0).toLocaleString('id-ID')} row tersimpan${db.tables?.length?' ke '+db.tables.join(', '):''}`;
  if(db.ok===false) return 'MySQL: '+db.message;
  return '';
}
function paintDbHealth(db){
  const el=$('dbHealth'); if(!el||!db) return;
  if(!db.enabled){el.className='alert alert-secondary small py-2';el.textContent='MySQL sync dimatikan · '+db.message+' '+(db.hint||'');return;}
  el.className='alert small py-2 '+(db.ready?'alert-success':db.connected?'alert-warning':'alert-danger');
  el.textContent=db.ready
    ? `MySQL siap · ${db.rows.toLocaleString('id-ID')} row · ${db.loads.toLocaleString('id-ID')} upload · ${db.tables} tabel · ${db.username}@${db.host}:${db.port}/${db.database}`
    : `${db.message||'MySQL belum siap.'}${db.hint?' · '+db.hint:''}`;
}
async function refreshDbHealth(){
  try{const r=await fetch('api.php?action=db-status',{cache:'no-store'});const d=await r.json();if(d.ok)paintDbHealth(d.db);}catch{}
}
async function resyncItem(item){
  if(!item.result?.attempt) return false;
  try{
    const r=await fetch('api.php?action=db-sync',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:item.id,attempt:item.result.attempt})});
    const d=await r.json();
    if(!d.ok){item.note='MySQL: '+(d.sync?.message||d.message||'HTTP '+r.status);updateRow(item);return false;}
    item.parse={...item.parse,db:d.sync};
    const dbNote=dbNoteText(d.sync);
    // Replace the MySQL part only; keep the parsing part of the note intact.
    const mysql=/ · MySQL: [^]*$/.exec(item.note);
    item.note=(mysql?item.note.slice(0,mysql.index):item.note)+(dbNote?' · '+dbNote:'');
    updateRow(item);return d.sync?.ok===true;
  }catch(e){item.note='MySQL: '+e.message;updateRow(item);return false;}
}
async function checkExcelHealth(){
 const el=$('excelHealth');
 try { const r=await fetch('api.php?action=health',{cache:'no-store'}); if(!r.ok) throw Error(); const d=await r.json(); const e=d.excel; el.className='alert small py-2 '+(e.ready?'alert-success':'alert-warning'); el.textContent=(e.ready?'Excel siap · ':'Excel belum siap · ')+e.message+(e.ready?'':' CSV tetap dapat diproses.'); if(d.db) paintDbHealth(d.db); }
 catch {el.className='alert alert-warning small py-2';el.textContent='Status PHP tidak dapat diperiksa. Pastikan aplikasi dijalankan melalui server PHP.';refreshDbHealth();}
}
checkExcelHealth();
