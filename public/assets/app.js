const $=id=>document.getElementById(id);
let rows=[], currentEdit=null;
const editModal=new bootstrap.Modal($('#editModal'));
function alertMsg(msg,type='danger'){ $('#alertArea').innerHTML=`<div class="alert alert-${type} alert-dismissible">${esc(msg)}<button class="btn-close" data-bs-dismiss="alert"></button></div>`; }
function esc(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
async function api(action,params={},method='GET'){
 const url='api.php?action='+encodeURIComponent(action)+(method==='GET'?'&'+new URLSearchParams(params):'');
 const r=await fetch(url,{method,headers:method==='GET'?{}:{'Content-Type':'application/json'},body:method==='GET'?undefined:JSON.stringify(params)});
 const j=await r.json(); if(!r.ok||j.error)throw new Error(j.error||'API-fel'); return j;
}
function localIso(d){const p=n=>String(n).padStart(2,'0');return `${d.getFullYear()}-${p(d.getMonth()+1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`;}
function toNs(v){
 const m=String(v).match(/^(.*?)(?:\\.(\\d+))?(Z|[+-]\\d\\d:\\d\\d)$/);
 if(!m) return String(BigInt(new Date(v).getTime())*1000000n);
 const baseMs=Date.parse(m[1]+m[3]);
 const frac=BigInt(((m[2]||'')+'000000000').slice(0,9));
 return String(BigInt(baseMs)*1000000n+frac);
}
function guessType(v){
 if(v==='true'||v==='false')return 'bool';
 if(v!==''&&!isNaN(Number(v)))return Number.isInteger(Number(v))?'int':'float';
 return 'string';
}
async function init(){
 const now=new Date(), from=new Date(now.getTime()-24*3600*1000);
 $('start').value=localIso(from);$('stop').value=localIso(now);
 try{
  const s=await api('settings');$('cfgUrl').value=s.url;$('connection').textContent=s.configured?'Konfigurerad':'Inställningar krävs';
  $('connection').className='badge '+(s.configured?'text-bg-success':'text-bg-warning');
  if(s.configured) await loadBuckets();
 }catch(e){alertMsg(e.message);}
}
async function loadBuckets(){
 const j=await api('buckets');$('bucket').innerHTML=(j.buckets||[]).map(b=>`<option value="${esc(b.name)}">${esc(b.name)}</option>`).join('');
 if(j.buckets?.length) await loadMeasurements();
}
async function loadMeasurements(){
 const b=$('bucket').value;if(!b)return;
 const j=await api('measurements',{bucket:b});
 const names=[...new Set(j.items.map(x=>x._value).filter(Boolean))];
 $('measurement').innerHTML=names.map(n=>`<option>${esc(n)}</option>`).join('');
 if(names.length)await loadFields();
}
async function loadFields(){
 const b=$('bucket').value;if(!b)return;
 const j=await api('fields',{bucket:b});
 const names=[...new Set(j.items.map(x=>x._value).filter(Boolean))];
 $('field').innerHTML='<option value="">Alla fields</option>'+names.map(n=>`<option>${esc(n)}</option>`).join('');
}
async function loadData(){
 try{
 const j=await api('data',{bucket:$('bucket').value,measurement:$('measurement').value,field:$('field').value,
  start:new Date($('start').value).toISOString(),stop:new Date($('stop').value).toISOString(),limit:$('limit').value});
 rows=j.rows||[];$('rowCount').textContent=`${rows.length} rader`;
 renderRows();
 }catch(e){alertMsg(e.message);}
}
function renderRows(){
 const body=$('dataRows');if(!rows.length){body.innerHTML='<tr><td colspan="6" class="p-4 text-secondary">Inga datapunkter hittades.</td></tr>';return;}
 body.innerHTML=rows.map((r,i)=>{
  const tags=Object.keys(r).filter(k=>!k.startsWith('_')&&!['result','table'].includes(k)).map(k=>`${k}=${r[k]}`).join(', ');
  const typ=guessType(r._value);
  return `<tr><td>${esc(r._time)}</td><td>${esc(r._field)}</td><td class="value-cell">${esc(r._value)}</td><td><span class="badge text-bg-light">${typ}</span></td><td class="tag-cell">${esc(tags||'—')}</td><td><button class="btn btn-sm btn-outline-primary" onclick="editRow(${i})">Redigera</button><button class="btn btn-sm btn-outline-danger" onclick="deleteRow(${i})">Radera punkt</button></td></tr>`;
 }).join('');
}
window.editRow=i=>{
 currentEdit=rows[i];$('editMeta').textContent=`${currentEdit._measurement} · ${currentEdit._field} · ${currentEdit._time}`;
 $('editValue').value=currentEdit._value;$('editType').value=guessType(currentEdit._value);editModal.show();
};
function tagsOf(r){const tags={};for(const [k,v] of Object.entries(r))if(!k.startsWith('_')&&!['result','table'].includes(k))tags[k]=v;return tags;}
$('saveEdit').onclick=async()=>{
 if(!currentEdit)return;
 try{
 await api('write',{bucket:$('bucket').value,measurement:currentEdit._measurement,tags:tagsOf(currentEdit),field:currentEdit._field,value:$('editValue').value,type:$('editType').value,time:toNs(currentEdit._time)},'POST');
 editModal.hide();alertMsg('Värdet har skrivits. Uppdatera tabellen för att läsa tillbaka.','success');await loadData();
 }catch(e){alertMsg(e.message);}
};
window.deleteRow=async i=>{
 const r=rows[i];if(!confirm(`Radera hela punkten?\n${r._measurement} · ${r._time}\nAlla fields på samma measurement/taggar/tid kan tas bort.`))return;
 try{await api('delete',{bucket:$('bucket').value,measurement:r._measurement,tags:tagsOf(r),time:toNs(r._time)},'POST');alertMsg('Delete-anrop skickat. Läs om data efteråt.','success');await loadData();}
 catch(e){alertMsg(e.message);}
};
$('createPoint').onclick=async()=>{
 try{
 const time=$('newTime').value||localIso(new Date());
 await api('write',{bucket:$('bucket').value,measurement:$('newMeasurement').value,tags:JSON.parse($('newTags').value||'{}'),
  field:$('newField').value,value:$('newValue').value,type:$('newType').value,time:toNs(time)},'POST');
 bootstrap.Modal.getInstance($('newModal')).hide();alertMsg('Datapunkt skapad.','success');await loadData();
 }catch(e){alertMsg(e.message);}
};
$('saveSettings').onclick=async()=>{
 try{
 const j=await api('settings',{url:$('cfgUrl').value,org:$('cfgOrg').value,token:$('cfgToken').value},'POST');
 bootstrap.Modal.getInstance($('settingsModal')).hide();$('cfgToken').value='';alertMsg('Anslutning sparad och InfluxDB svarar.','success');await loadBuckets();
 }catch(e){alertMsg(e.message);}
};
$('bucket').onchange=loadMeasurements;$('measurement').onchange=()=>{};$('load').onclick=loadData;
$('export').onclick=()=>{
 const blob=new Blob([JSON.stringify(rows,null,2)],{type:'application/json'}),a=document.createElement('a');
 a.href=URL.createObjectURL(blob);a.download='influxdb-export.json';a.click();URL.revokeObjectURL(a.href);
};
init();
