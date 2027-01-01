{
const $=s=>document.querySelector(s),$$=s=>[...document.querySelectorAll(s)];
const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const WD=['So','Mo','Di','Mi','Do','Fr','Sa'],MO=['Jan','Feb','März','Apr','Mai','Juni','Juli','Aug','Sep','Okt','Nov','Dez'];
const ST={ja:'Zusage',nein:'Absage',vielleicht:'Vielleicht'};
const ls={get:k=>{try{return localStorage.getItem(k)||''}catch(e){return''}},set:(k,v)=>{try{v?localStorage.setItem(k,v):localStorage.removeItem(k)}catch(e){}}};
let tokens=[];try{tokens=JSON.parse(ls.get('rhf-tokens')||'[]').filter(t=>/^[a-f0-9]{32}$/.test(t))}catch(e){}
// Umzug von der alten Adresse: umzug/index.html gibt die Zugänge im #-Teil der Adresse mit (wird nie an den Server geschickt).
if(location.hash.startsWith('#umzug=')){const add=decodeURIComponent(location.hash.slice(7)).split(',').filter(t=>/^[a-f0-9]{32}$/.test(t));
  tokens=[...new Set([...tokens,...add])];ls.set('rhf-tokens',tokens.length?JSON.stringify(tokens):'');try{history.replaceState(null,'',location.pathname+location.search)}catch(e){}}
const APPV='5.21';
// Verwaltungsmodus (./?verwaltung bzw. admin.html): eigene Anmeldung mit Benutzername + Passwort, getrennt vom Mitglieder-Zugang.
const ADMIN=new URLSearchParams(location.search).has('verwaltung');
try{sessionStorage.removeItem('rhf-vs')}catch(e){} // früher lag hier der Notfallcode; jetzt nur noch eine befristete Sitzung
const ss={get:k=>{try{return sessionStorage.getItem(k)||''}catch(e){return''}},set:(k,v)=>{try{v?sessionStorage.setItem(k,v):sessionStorage.removeItem(k)}catch(e){}}};
let sess=ADMIN?ss.get('rhf-sess'):'';
const setClub=c=>{if(!c)return;$('#club').textContent=c;document.title='Teamkabine · '+c};
const ROLE_L={vorstand:'Abteilungsleitung',trainer:'Trainer',material:'Material'};
let remindEmails={},teamsAll=[],teamSet=false,vs='',loginUsers={},sessMember='',myInv=[],invItems=[],rides=[],bring=[],openX={},invF={cat:'',size:'',asg:'',loc:'',cond:'',q:'',old:false},invEdit=null,me=ls.get('rhf-me'),myIds=[],events=[],members=[],answers=[],invites=[],admin=false,perms=[],actAs=[],rolesAll=['vorstand','trainer','material'],showPast=false,team='',loaded=false,view='list',shown={};
const saveTokens=()=>ls.set('rhf-tokens',tokens.length?JSON.stringify(tokens):'');
const pd=s=>{const[y,m,d]=String(s).split('-').map(Number);return new Date(y,(m||1)-1,d||1)};
const today=()=>{const t=new Date();return new Date(t.getFullYear(),t.getMonth(),t.getDate())};
const ymd=d=>d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');
const fmtCode=c=>String(c).slice(0,4)+'-'+String(c).slice(4);
let tt;const toast=m=>{const t=$('#toast');t.textContent=m;t.classList.add('on');clearTimeout(tt);tt=setTimeout(()=>t.classList.remove('on'),2600)};
const status=(m,warn)=>{const s=$('#status');s.hidden=!m;s.textContent=m||'';s.className='note'+(warn?' warn':'')};
const tName=id=>(teamsAll.find(t=>t.id===id)||{}).name||'';
const tNames=ids=>(ids||[]).map(tName).filter(Boolean);
const tBoxes=(sel,checked)=>{const f=$(sel);if(!f)return;const keep=checked??[...f.querySelectorAll('input:checked')].map(i=>i.value);f.hidden=!teamsAll.length&&sel!=='#e-teams';
  f.querySelector('div').innerHTML=teamsAll.length?teamsAll.map(t=>`<label><input type="checkbox" value="${esc(t.id)}"${keep.includes(t.id)?' checked':''}>${esc(t.name)}</label>`).join(''):'<span class="small">Noch keine Mannschaften angelegt.</span>'};
const tPicked=el=>[...el.querySelectorAll('fieldset.tms input:checked')].map(i=>i.value);
async function loadPublicTeams(){try{const r=await fetch('api.php?action=teams',{cache:'no-store'});const j=await r.json();setClub(j.club);teamsAll=j.teams||[];tBoxes('#r-teams');tBoxes('#r-coach')}catch(e){}}
async function copy(text){try{await navigator.clipboard.writeText(text);toast('Kopiert')}catch(e){toast('Kopieren nicht möglich, bitte von Hand markieren.')}}

async function api(body,extra){
  const opt={headers:ADMIN?{'X-Sitzung':extra?.sess??sess,'X-Vorstandscode':extra?.vs??vs}:{'X-Zugang':(extra?.tokens||tokens).join(',')},cache:'no-store'};
  if(body){opt.method='POST';opt.headers['Content-Type']='application/json';opt.body=JSON.stringify(body)}
  let r,j={};
  // Bis zu 3 Versuche, wenn der Webserver selbst ablehnt (403/429 ohne Antwort der App, also nie bei PHP angekommen)
  // oder beim Laden die Verbindung kurz weg ist. Eigene Fehler der App (mit "fehler") werden nie wiederholt.
  for(let n=0;;n++){
    let net=false,own=false;
    try{r=await fetch(extra?.url||'api.php',opt);const t=await r.text();try{j=JSON.parse(t);own=true}catch(e){j={}}}catch(e){net=true}
    const again=n<2&&(net?!body:(!r.ok&&!own&&[403,429].includes(r.status)));
    if(!again){if(net)throw{offline:true,msg:'Keine Verbindung. Bitte später erneut versuchen.'};break}
    await new Promise(res=>setTimeout(res,700+n*800));
  }
  if(!r.ok)throw{status:r.status,msg:j.fehler||j.warn||(r.status===403?'Der Server hat kurz blockiert. Bitte noch einmal tippen.':'Fehler '+r.status),warn:j.warn};
  return j;
}
function showGate(){loaded=false;$('#gate').hidden=false;$('#app').hidden=$('#nav').hidden=$('#me-wrap').hidden=true;
  if(ADMIN){$('#gate-h').textContent='Verwaltung';$('#gate-tabs').hidden=true;if(![...$$('[data-g]')].some(f=>!f.hidden&&(f.dataset.g==='adm'||f.dataset.g==='vs')))setGate('adm')}}
function setGate(g){$$('[data-gate]').forEach(b=>b.setAttribute('aria-pressed',b.dataset.gate===g));$$('[data-g]').forEach(f=>f.hidden=f.dataset.g!==g)}
function setView(v){view=v;$$('[data-view]').forEach(b=>b.setAttribute('aria-selected',b.dataset.view===v));$$('[data-v]').forEach(d=>d.hidden=d.dataset.v!==v);window.scrollTo(0,0)}
async function refresh(){
  if(ADMIN?(!sess&&!vs):!tokens.length){showGate();loadPublicTeams();return}
  try{
    const j=await api();
    if(j.version&&j.version!==APPV){let done='';try{done=sessionStorage.getItem('rhf-rl')||''}catch(e){}if(done!==j.version){try{sessionStorage.setItem('rhf-rl',j.version)}catch(e){}location.reload();return}}
    setClub(j.club);teamsAll=j.teams||[];events=j.events||[];members=j.members||[];answers=j.answers||[];invites=j.invites||[];admin=!!j.admin;myIds=j.me||[];perms=j.perms||(admin?['verwaltung','termine','einladen','material']:[]);actAs=j.actAs||myIds;rolesAll=j.roles||rolesAll;myInv=j.myInventory||[];rides=j.rides||[];bring=j.bring||[];loginUsers=j.loginUsers||{};remindEmails=j.remindEmails||{};if(document.activeElement!==$('#m-mail'))$('#m-mail').value=remindEmails[myIds[0]]||'';$('#m-test').hidden=!remindEmails[myIds[0]];$('#f-mail').hidden=!myIds.length;sessMember=j.sessionMember||'';
    tokMap={};(j.meMap||[]).forEach((id,i)=>{if(id)tokMap[id]=tokens[i]});
    if(j.meMap&&j.meMap.some(x=>!x)){tokens=tokens.filter((t,i)=>j.meMap[i]);saveTokens()}
    if(!loaded){loaded=true;setTimeout(pushInit,0);$('#gate').hidden=true;$('#app').hidden=$('#nav').hidden=false;if(ADMIN)setView(perms.includes('termine')||perms.includes('verwaltung')?'adm':perms.includes('material')?'mat':'list')}
    if(ADMIN&&perms.includes('material'))loadInv();
    status('');render();
  }catch(e){
    if(e.status===401&&ADMIN){const was=loaded;sess=vs='';ss.set('rhf-sess','');ss.set('rhf-vs','');showGate();setGate('adm');$('#a-err').textContent=was?'Deine Anmeldung ist abgelaufen. Bitte neu anmelden.':''}
    else if(e.status===401){tokens=[];saveTokens();showGate();loadPublicTeams();setGate('reg');$('#r-err').textContent=loaded?'Dein Zugang gilt nicht mehr. Bitte neu anmelden.':''}
    else if(!loaded){showGate();loadPublicTeams();$(ADMIN?'#a-err':'#r-err').textContent=e.msg}
    else status(e.msg+' Die Anzeige ist evtl. nicht aktuell.',true);
  }
}
function render(){
  const byId=Object.fromEntries(members.map(m=>[m.id,m]));
  const has=p=>perms.includes(p);
  if(!actAs.includes(me))me=actAs[0]||'';ls.set('rhf-me',me);
  const mine=actAs.map(id=>byId[id]).filter(Boolean),own=myIds.map(id=>byId[id]).filter(Boolean);
  const roleTxt=[...new Set(own.flatMap(m=>m.roles||[]))].map(r=>ROLE_L[r]).filter(Boolean).join(', ');
  const mw=$('#me-wrap');mw.hidden=!mine.length&&!ADMIN;
  if(ADMIN){const who=sessMember?(byId[sessMember]||{}).name:'Notfallzugang (Notfallcode)';
    mw.innerHTML=`Verwaltung<span class="me-name">${esc(who||'')}${roleTxt?`<span class="badge">${esc(roleTxt)}</span>`:''}</span>`}
  else
  mw.innerHTML=mine.length?`Angemeldet als<span class="me-name">${esc((own[0]||mine[0]).name)}${mine.length>1?`<small class="fam"> + ${esc(mine.filter(m=>m!==(own[0]||mine[0])).map(m=>m.name.split(' ')[0]).join(', '))}</small>`:''}${roleTxt?`<span class="badge">${esc(roleTxt)}</span>`:''}</span>`:'';
  const anyAdm=ADMIN&&(has('termine')||has('einladen')||has('verwaltung'));
  $('#tab-adm').hidden=!anyAdm;if(!anyAdm&&view==='adm')setView('list');
  $('#tab-mat').hidden=!(ADMIN&&has('material'));if($('#tab-mat').hidden&&view==='mat')setView('list');
  $('[data-view=prof]').hidden=ADMIN;if(ADMIN&&view==='prof')setView(anyAdm?'adm':'list');
  $('#adm-logout').hidden=$('#to-app').hidden=!ADMIN;
  const roleOwn=own.filter(m=>(m.roles||[]).length);$('#sec-login').hidden=ADMIN||!roleOwn.length;
  $('#login-list').innerHTML=roleOwn.map(m=>`<form class="grid" data-login="${esc(m.id)}" style="margin-top:10px">
    ${roleOwn.length>1?`<p class="full" style="margin:0;font-weight:600">${esc(m.name)}</p>`:''}
    <p class="full small" style="margin:0">${loginUsers[m.id]?`Dein Benutzername: <b>${esc(loginUsers[m.id])}</b>. Hier kannst du ein neues Passwort festlegen.`:'Lege einmalig Benutzername und Passwort fest.'}</p>
    <label>Benutzername<input data-lu value="${esc(loginUsers[m.id]||'')}" autocomplete="username" autocapitalize="none" maxlength="30" required></label>
    <label>Passwort (mind. 10 Zeichen)<input data-lp type="password" autocomplete="new-password" minlength="10" required></label>
    <label class="full"><button class="pri" type="submit">${loginUsers[m.id]?'Passwort ändern':'Zugang anlegen'}</button></label>
    ${loginUsers[m.id]?`<p class="full" style="margin:0"><button type="button" class="ghost del" data-rmlogin="${esc(m.id)}">Verwaltungs-Zugang löschen</button></p>`:''}
  </form>`).join('');
  $('#sec-inv').hidden=!has('einladen');$('#sec-teams').hidden=!has('verwaltung');$('#sec-ev').hidden=!has('termine');$('#sec-mem').hidden=!has('termine');$('#mem-h').textContent=has('verwaltung')?'Mitglieder und Rollen':'Mitglieder';$('#mem-roles').hidden=!has('verwaltung');$('#sec-restore').hidden=!has('verwaltung');
  $('#sec-link').hidden=!own.length;$('#r2-child-wrap').hidden=!own.length;
  $('#l-parent-wrap').hidden=own.length<2;
  $('#l-parent').innerHTML=own.map(m=>`<option value="${esc(m.id)}">${esc(m.name)}</option>`).join('');
  const myTeams=[...new Set(mine.flatMap(m=>m.teams||[]))];
  if(!teamSet)team=myTeams.length?'mine':'';
  if(team&&team!=='mine'&&!teamsAll.some(t=>t.id===team))team='';
  if(team==='mine'&&!myTeams.length)team='';
  const tChips=[...(myTeams.length?[{id:'mine',name:'Meine Mannschaften'}]:[]),{id:'',name:'Alle'}];
  $('#filt').innerHTML=teamsAll.length?tChips.map(t=>`<button class="chip" data-team="${esc(t.id)}" aria-pressed="${t.id===team}">${esc(t.name)}</button>`).join('')
    +`<select id="teamsel" aria-label="Mannschaft wählen" class="chipsel${team&&team!=='mine'?' on':''}"><option value="">Mannschaft …</option>${teamsAll.map(t=>`<option value="${esc(t.id)}"${t.id===team?' selected':''}>${esc(t.name)}</option>`).join('')}</select>`:'';
  tBoxes('#r2-teams');$('#ver').textContent='Version '+APPV;
  const t0=today();
  visibleEv=e=>!team||!(e.teams||[]).length||(team==='mine'?e.teams.some(t=>myTeams.includes(t)):e.teams.includes(team));
  let list=events.filter(visibleEv).filter(e=>showPast||pd(e.date)>=t0).sort((a,b)=>(a.date+(a.time||'')).localeCompare(b.date+(b.time||'')));
  if(showPast)list.reverse();
  $('#events').innerHTML=list.length?list.map(card).join(''):`<div class="empty"><h3>Keine anstehenden Termine</h3><p>${has('termine')?'Unter „Verwaltung“ lassen sich Trainings und Spiele anlegen.':'Abteilungsleitung und Trainer tragen Trainings und Spiele hier ein.'}</p></div>`;
  const nm=id=>(byId[id]||{}).name||'';
  $('#sec-mymat').hidden=ADMIN||!myInv.length;
  $('#mymat').innerHTML=myInv.map(i=>`<li><div><b>${esc(i.inventoryNumber)} · ${esc(i.name)}</b>${i.color?' '+esc(i.color):''}${i.size?' · Gr. '+esc(i.size):''}<br><small>${esc(i.category)}${actAs.length>1?' · für '+esc((byId[i.assignedMemberId]||{}).name||''):''} · ${i.checkout?`<b class="out">mitgenommen seit ${new Date(i.checkout.at*1000).toLocaleDateString('de-DE')}</b>`:'liegt in der '+esc(i.location||'Turnhalle')}</small></div>${i.checkout?`<button class="pri sm" data-cret="${esc(i.id)}">Zurück­gegeben</button>`:`<button class="ghost" data-cout="${esc(i.id)}">Mitnehmen</button>`}</li>`).join('');
  $('#profiles').innerHTML=mine.length?mine.map(m=>{const ti=myIds.indexOf(m.id),isOwn=myIds.includes(m.id);
    const kids=members.filter(k=>(k.guardians||[]).includes(m.id)),gs=(m.guardians||[]).filter(g=>byId[g]);
    return`<div class="prof" data-mid="${esc(m.id)}">
    ${isOwn?'':`<p class="rel" style="margin-top:0">Verknüpftes Kind</p>`}
    <form class="grid" data-upd><label class="full">Name<input data-n value="${esc(m.name)}" maxlength="60" required></label>
    ${plQ('pl-'+m.id,m.player!==false,isOwn?'Für wen nutzt du die App?':'Spielt oder trainiert selbst?')}<div class="full tq"${m.player===false?' hidden':''}>${teamQ(m,isOwn?'Ich':esc(m.name.split(' ')[0]))}</div>
    <label class="full"><button class="pri" type="submit">Änderungen speichern</button></label></form>
    ${(m.roles||[]).length?`<p class="rel">Rollen: ${esc(m.roles.map(r=>ROLE_L[r]).join(', '))}</p>`:''}
    ${gs.length?`<div class="rel">Eltern: ${gs.map(g=>`${esc(nm(g))} <button class="ghost" data-unlink="${esc(m.id)}" data-par="${esc(g)}">Verknüpfung lösen</button>`).join(' ')}</div>`:''}
    ${isOwn&&kids.length?`<p class="rel">Kinder: ${esc(kids.map(k=>k.name).join(', '))}</p>`:''}
    <div class="btns">${tokenFor(m.id)?`<button class="ghost" data-tok="${ti}">${shown[m.id]?'Zugangscode ausblenden':'Zugangscode für weiteres Gerät'}</button>`:''}<button class="ghost del" data-delme>Profil und alle Antworten löschen</button></div>
    ${shown[m.id]?`<p class="small" style="margin-top:10px">Mit diesem Code meldest du dich auf einem anderen Gerät an („Schon angemeldet“). Behandle ihn wie ein Passwort.</p><div class="codebox">${esc(tokenFor(m.id))}</div><div class="btns"><button class="ghost" data-copytok="${esc(m.id)}">Kopieren</button></div>`:''}
  </div>`}).join(''):'<p class="small">Du bist nur mit dem Notfallcode angemeldet und hast kein eigenes Profil. Mit einem Einladungscode kannst du dich unten selbst anmelden.</p>';
  if(!anyAdm)return;
  if($('#wa-kind'))waSync();
  tBoxes('#e-teams');
  const cnt=id=>{const ms=members.filter(m=>(m.teams||[]).includes(id)),tr=ms.filter(m=>m.player!==false&&(m.coach||[]).includes(id)).length,p=ms.filter(m=>m.player!==false).length-tr,o=ms.length-p-tr;return(p===1?'1 Spieler':p+' Spieler')+(tr?' · '+tr+' Trainer':'')+(o?' · '+o+(o===1?' Elternteil/Betreuer':' Eltern/Betreuer'):'')};
  $('#adm-teams').innerHTML=teamsAll.length?teamsAll.map(t=>`<li data-tid="${esc(t.id)}"><input value="${esc(t.name)}" maxlength="40" aria-label="Name der Mannschaft"><small class="small">${cnt(t.id)}</small><button class="ghost" data-rent>Umbenennen</button><button class="ghost del" data-delteam>Löschen</button></li>`).join(''):'<li><span>Noch keine Mannschaften.</span></li>';
  $('#inv').innerHTML=invites.length?invites.map(i=>`<li><code>${esc(fmtCode(i.code))}</code><small>${i.note?esc(i.note)+' · ':''}gültig bis ${new Date(i.expires*1000).toLocaleDateString('de-DE')}</small><button class="ghost" data-copyinv="${esc(i.code)}">Kopieren</button><button class="ghost" data-invnote="${esc(i.code)}">Notiz</button><button class="ghost del" data-delinv="${esc(i.code)}">Löschen</button>${editInv===i.code?`<form class="evedit" data-invnoteform="${esc(i.code)}" style="flex-basis:100%"><input data-n maxlength="60" value="${esc(i.note||'')}" placeholder="z. B. an wen du den Code geschickt hast" aria-label="Notiz"><div class="btns"><button class="pri" type="submit">Speichern</button><button class="ghost" type="button" data-invnote="${esc(i.code)}">Abbrechen</button></div></form>`:''}</li>`).join(''):'<li><small>Keine offenen Codes.</small></li>';
  $('#copy-inv').hidden=!invites.length;
  { const seen={},dups=[];events.forEach(e=>{const k=[e.date,e.time||'',e.type,[...(e.teams||[])].sort().join()].join('|');if(seen[k])dups.push(e);else seen[k]=1});
    $('#dup-box').hidden=!dups.length;if(dups.length)$('#dup-box').innerHTML=`<b>${dups.length} ${dups.length>1?'doppelte Termine':'doppelter Termin'} gefunden</b><p class="small" style="margin:4px 0 8px">Gleiches Datum, gleicher Beginn, gleiche Art und Mannschaften. Beim Zusammenführen bleibt je Termin einer übrig, Zu- und Absagen, Fahrten und Mitbringlisten wandern mit.</p><button class="pri" type="button" id="dup-merge">Zusammenführen</button>`; }
  const evAll=[...events].sort((a,b)=>a.date.localeCompare(b.date)).filter(e=>pd(e.date)>=t0||showPast),evShow=evAllOpen?evAll:evAll.slice(0,8);
  $('#adm-ev').innerHTML=evShow.map(e=>{const d=pd(e.date);return`<li class="mem" data-eid="${esc(e.id)}"><span>${WD[d.getDay()]} ${d.getDate()}. ${MO[d.getMonth()]} ${e.time?esc(e.time)+' ':''}· ${esc(e.title||e.type)}${tNames(e.teams).length?' · '+esc(tNames(e.teams).join(', ')):''}${e.cancelled?' · <b style="color:var(--no)">fällt aus</b>':''}</span><button class="ghost" data-editev>Ändern</button><button class="ghost del" data-delev="${esc(e.id)}">Löschen</button>
    ${editEv===e.id?`<form class="grid evedit full" data-evedit style="flex-basis:100%"><label>Art<select name="type">${['Training','Spiel','Turnier','Sonstiges'].map(t=>`<option${t===e.type?' selected':''}>${t}</option>`).join('')}</select></label><label>Datum<input name="date" type="date" value="${esc(e.date)}"></label><div class="times full"><label>Treffen<input name="meet" type="time" value="${esc(e.meet||'')}"></label><label>Beginn<input name="time" type="time" value="${esc(e.time||'')}"></label><label>Ende<input name="end" type="time" value="${esc(e.end||'')}"></label></div><fieldset class="tms full"><legend>Für welche Mannschaften? (keine Auswahl = alle)</legend><div>${teamsAll.length?teamsAll.map(t=>`<label><input type="checkbox" value="${esc(t.id)}"${(e.teams||[]).includes(t.id)?' checked':''}>${esc(t.name)}</label>`).join(''):'<span class="small">Noch keine Mannschaften angelegt.</span>'}</div></fieldset><label class="full">Titel<input name="title" maxlength="80" value="${esc(e.title||'')}"></label><label class="full">Ort<input name="place" maxlength="120" value="${esc(e.place||'')}"></label><label class="full">Hinweis<input name="note" maxlength="200" value="${esc(e.note||'')}"></label><label class="check full"><input type="checkbox" name="cancelled"${e.cancelled?' checked':''}> Termin fällt aus (bleibt sichtbar, Antworten sind gesperrt)</label><div class="btns full"><button class="pri" type="submit">Speichern</button><button class="ghost" type="button" data-editev>Abbrechen</button></div></form>`:''}</li>`}).join('')||'<li><span class="small">Keine kommenden Termine.</span></li>';
  $('#adm-ev-more').hidden=evAll.length<=8;$('#adm-ev-more').textContent=evAllOpen?'Weniger zeigen':`Alle ${evAll.length} Termine zeigen`;
  // Beteiligung der letzten 8 Wochen
  if(has('termine')){const from=new Date(t0);from.setDate(from.getDate()-56);const pastEv=events.filter(e=>!e.cancelled&&pd(e.date)<t0&&pd(e.date)>=from);
    const rows=members.filter(m=>m.player!==false).map(m=>{const mine=pastEv.filter(e=>rel_(e).some(r=>r.id===m.id));const yes=mine.filter(e=>answers.some(a=>a.eventId===e.id&&a.memberId===m.id&&a.status==='ja')).length;return{m,n:mine.length,yes}}).filter(r=>r.n).sort((a,b)=>b.yes/b.n-a.yes/a.n||String(a.m.name).localeCompare(String(b.m.name),'de'));
    $('#adm-stats').innerHTML=rows.length?rows.map(r=>`<div class="stat"><span>${esc(r.m.name)}</span><span class="bar2"><i style="width:${Math.round(r.yes/r.n*100)}%"></i></span><b>${r.yes}/${r.n}</b></div>`).join(''):'<p class="small">Noch keine vergangenen Termine in den letzten 8 Wochen.</p>'}
  $('#sec-stats').hidden=!has('termine');
  // Untermenü der Verwaltung: immer nur ein Bereich sichtbar
  const nUp=events.filter(e=>pd(e.date)>=t0).length;
  const SUBS=[['ev','Termine','termine',nUp],['mem','Mitglieder','termine',members.length],['inv','Einladungen','einladen',invites.length],['teams','Mannschaften','verwaltung',teamsAll.length],['stats','Beteiligung','termine'],['restore','Sicherung','verwaltung']].filter(x=>has(x[2]));
  if(!SUBS.some(x=>x[0]===admSub))admSub=(SUBS[0]||[''])[0];
  $('#adm-sub').innerHTML=SUBS.length>1?SUBS.map(([k,l,,n])=>`<button type="button" data-sub="${k}" aria-current="${k===admSub}">${l}${n!==undefined?` <span class="cnt">${n}</span>`:''}</button>`).join(''):'';
  SUBS.forEach(([k])=>{if(k!==admSub)$('#sec-'+k).hidden=true});
  $('#adm-mem').innerHTML=[...members].sort((a,b)=>String(a.name).localeCompare(String(b.name),'de')).map(m=>{const info=[tNames((m.teams||[]).filter(t=>!(m.coach||[]).includes(t))).join(', '),(m.coach||[]).length?'Trainer: '+tNames(m.coach).join(', '):'',m.player===false?'nur für Kind/Helfer':'',(m.guardians||[]).filter(g=>byId[g]).length?'Eltern: '+(m.guardians||[]).map(nm).filter(Boolean).join(', '):'',(()=>{const k=members.filter(k=>(k.guardians||[]).includes(m.id)).map(k=>k.name);return k.length?'Kinder: '+k.join(', '):''})()].filter(Boolean).join(' · ');
    return`<li class="mem" data-rmid="${esc(m.id)}"><span>${esc(m.name)}${info?`<br><small class="small">${esc(info)}</small>`:''}</span>${has('verwaltung')?`<span class="roles">${rolesAll.map(r=>`<button class="chip" data-role="${esc(r)}" aria-pressed="${(m.roles||[]).includes(r)}">${esc(ROLE_L[r]||r)}</button>`).join('')}</span>`:''}<button class="ghost" data-mteams>Mannschaften</button>${has('verwaltung')?`<button class="ghost" data-mpar>Bearbeiten</button><button class="ghost" data-mtok>Neuer Zugangscode</button><button class="ghost del" data-delmem="${esc(m.id)}">Entfernen</button>`:''}
    ${editPar===m.id?(()=>{const kidsOf=members.filter(k=>(k.guardians||[]).includes(m.id)).map(k=>k.id),others=[...members].filter(x=>x.id!==m.id),box=(arr,sel)=>arr.map(x=>`<label><input type="checkbox" value="${esc(x.id)}"${sel.includes(x.id)?' checked':''}>${esc(x.name)}</label>`).join('');
      return`<form class="evedit grid" data-mparform style="flex-basis:100%"><label class="full">Name<input data-n value="${esc(m.name)}" maxlength="60" required></label>
      ${plQ('mpl-'+m.id,m.player!==false,'Wofür nutzt '+esc(m.name.split(' ')[0])+' die App?')}
      <fieldset class="tms full" data-c><legend>Ist Elternteil von (darf für diese Kinder zu- und absagen)</legend><div style="max-height:220px;overflow:auto">${box(others.sort((a,b)=>(a.player===false)-(b.player===false)||String(a.name).localeCompare(String(b.name),'de')),kidsOf)}</div></fieldset>
      <fieldset class="tms full" data-pg><legend>Hat als Eltern (diese dürfen für die Person zu- und absagen)</legend><div style="max-height:220px;overflow:auto">${box(others.sort((a,b)=>(a.player!==false)-(b.player!==false)||String(a.name).localeCompare(String(b.name),'de')),m.guardians||[])}</div></fieldset>
      <div class="btns full"><button class="pri" type="submit">Speichern</button><button class="ghost" type="button" data-mpar>Abbrechen</button></div></form>`})():''}
    ${newTok.id===m.id?`<div class="evedit" style="flex-basis:100%"><b>Neuer Zugangscode für ${esc(m.name)}</b><p class="small" style="margin:4px 0">Der alte Code gilt nicht mehr. Schick diese Nachricht an ${esc(m.name.split(' ')[0])} oder die Eltern. Wer auf den Link tippt, ist sofort angemeldet.</p><textarea id="tok-text" rows="6" style="width:100%" readonly>${esc(newTok.text)}</textarea><div class="btns"><button class="pri" type="button" id="tok-copy">Kopieren</button><a class="ghost btnlink" target="_blank" rel="noopener" href="https://wa.me/?text=${encodeURIComponent(newTok.text)}">In WhatsApp öffnen</a><button class="ghost" type="button" id="tok-close">Fertig</button></div></div>`:''}
    ${editMem===m.id?`<form class="evedit grid" data-mtform style="flex-basis:100%">${teamsAll.length?teamQ(m,esc(m.name)):'<span class="small">Noch keine Mannschaften angelegt.</span>'}<div class="btns"><button class="pri" type="submit">Speichern</button><button class="ghost" type="button" data-mteams>Abbrechen</button></div></form>`:''}</li>`}).join('')||'<li><span>Noch hat sich niemand angemeldet.</span></li>';
}
let editInv='',tokMap={},visibleEv=()=>true,editEv='',editMem='',editPar='',newTok={},evAllOpen=false,admSub=ss.get('rhf-sub')||'ev';
const tokenFor=id=>tokMap[id]||'';
const RIDE_TYPES=['Spiel','Turnier','Sonstiges'];
function rel_(e){const et=e.teams||[];return members.filter(m=>m.player!==false&&(!et.length||(m.teams||[]).some(t=>et.includes(t))))}
function until(d){const n=Math.round((d-today())/86400000);return n===0?'heute':n===1?'morgen':n>1&&n<14?`in ${n} Tagen`:''}
function initials(n){return String(n||'?').split(/\s+/).map(x=>x[0]).slice(0,2).join('').toUpperCase()}
// „Für wen nutzt du die App?“ als klare Frage mit zwei Antworten (statt eines Häkchens, das man herausnehmen muss).
const plQ=(name,val,legend)=>`<fieldset class="tms pq full" data-pqf><legend>${legend}</legend><div><label><input type="radio" data-pl name="${name}" value="1" required${val===true?' checked':''}>Für mich: Ich spiele oder trainiere selbst</label><label><input type="radio" data-pl name="${name}" value="0" required${val===false?' checked':''}>Nur für mein Kind oder als Helfer (z. B. Fahrer)</label></div></fieldset>`;
const plVal=f=>(f.querySelector('[data-pl]:checked')||{}).value==='1';
// Spieler oder Trainer je Gruppe: zwei Listen „Ich spiele in“ und „Ich trainiere“.
const teamQ=(m,who)=>teamsAll.length?`<fieldset class="tms full" data-tp><legend>${who} spielt in</legend><div>${teamsAll.map(t=>`<label><input type="checkbox" value="${esc(t.id)}"${(m.teams||[]).includes(t.id)&&!(m.coach||[]).includes(t.id)?' checked':''}>${esc(t.name)}</label>`).join('')}</div></fieldset><fieldset class="tms full" data-tc><legend>${who} trainiert</legend><div>${teamsAll.map(t=>`<label><input type="checkbox" value="${esc(t.id)}"${(m.coach||[]).includes(t.id)?' checked':''}>${esc(t.name)}</label>`).join('')}</div></fieldset>`:'';
const teamPick=f=>{const g=sel=>[...f.querySelectorAll(sel+' input:checked')].map(i=>i.value),coach=g('[data-tc]');return{teams:[...new Set([...g('[data-tp]'),...coach])],coach}};
// Ist jemand bei diesem Termin Trainer? Ja, wenn er alle betroffenen Gruppen trainiert und in keiner davon spielt.
const coachAt=(m,e)=>{const c=m.coach||[];if(!c.length)return false;const et=e.teams||[],inter=(m.teams||[]).filter(t=>!et.length||et.includes(t));return inter.length>0&&inter.every(t=>c.includes(t))};
function card(e){
  const d=pd(e.date),past=d<today()||!!e.cancelled,byId=Object.fromEntries(members.map(m=>[m.id,m])),nm=id=>(byId[id]||{}).name||'';
  const et=e.teams||[],rel=rel_(e);
  const by={ja:[],nein:[],vielleicht:[],offen:[]},amap={};
  answers.filter(a=>a.eventId===e.id).forEach(a=>amap[a.memberId]=a);
  rel.forEach(m=>{const a=amap[m.id];by[a&&by[a.status]?a.status:'offen'].push({m,a})});
  const n=rel.length||1,w=k=>(by[k].length/n*100).toFixed(1)+'%';
  const li=arr=>arr.length?arr.map(({m,a})=>`<li><span class="av">${esc(initials(m.name))}</span><span>${esc(m.name)}${coachAt(m,e)?' <small class="tr">Trainer</small>':''}${a&&a.comment?`<em>${esc(a.comment)}</em>`:''}</span></li>`).join(''):'<li class="none">–</li>';
  // Wer aus meiner Familie antwortet für diesen Termin?
  const people=actAs.map(id=>byId[id]).filter(m=>m&&(rel.some(r=>r.id===m.id)||amap[m.id]));
  const ansRows=past?'':people.length?people.map(m=>{const a=amap[m.id]||{};return`<div class="prow" data-mid="${esc(m.id)}">
      ${people.length>1||!myIds.includes(m.id)?`<div class="pn"><span class="av">${esc(initials(m.name))}</span>${esc(m.name)}</div>`:''}
      <div class="ans">${[['ja','yes','Zusage','✓'],['nein','no','Absage','✕'],['vielleicht','may','Vielleicht','?']].map(([k,c,l,ic])=>`<button class="${c}" data-ans="${k}" aria-pressed="${a.status===k}"><span aria-hidden="true">${ic}</span> ${l}</button>`).join('')}</div>
      <div class="cm"><input data-cm placeholder="Kommentar, z. B. komme später" value="${esc(a.comment||'')}" maxlength="140" aria-label="Kommentar für ${esc(m.name)}"><button class="ghost" data-savecm>Senden</button></div></div>`}).join('')
    :actAs.length?`<p class="hint">${actAs.some(id=>(byId[id]||{}).player!==false)?'Dieser Termin ist nicht für deine Mannschaften.':actAs.length===myIds.length?'Du bist noch mit keinem Kind verknüpft. Unter „Mein Profil“ kannst du dein Kind verknüpfen, oder die Abteilungsleitung erledigt das für dich.':'Für diesen Termin ist niemand aus deiner Familie eingeplant.'}</p>`:'';
  // Fahrgemeinschaften
  const er=rides.filter(r=>r.eventId===e.id),free=er.reduce((x,r)=>x+Math.max(0,r.seats-(r.riders||[]).length),0);
  const showRides=RIDE_TYPES.includes(e.type)||er.length;
  const inRide=id=>er.find(r=>(r.riders||[]).includes(id)||r.driverId===id);
  const kidsNoRide=actAs.filter(id=>!inRide(id));
  const ridesHtml=!showRides?'':`<details data-x="r"${openX[e.id+'r']?' open':''}><summary>🚗 Fahrgemeinschaften <span class="pill">${er.length?`${er.length} ${er.length>1?'Fahrten':'Fahrt'} · ${free} frei`:'noch keine'}</span></summary>
    ${er.map(r=>{const left=r.seats-(r.riders||[]).length,mineR=actAs.includes(r.driverId);return`<div class="ride" data-ride="${esc(r.id)}">
      <div class="rh"><b>${esc(nm(r.driverId))}</b> fährt${r.from?` ab ${esc(r.from)}`:''}${r.time?` um ${esc(r.time)}`:''}<span class="pill ${left?'ok':'full'}">${left?left+' frei':'voll'}</span></div>
      ${r.note?`<div class="small">${esc(r.note)}</div>`:''}
      <div class="seats">${Array.from({length:r.seats},(_,k)=>{const rid=(r.riders||[])[k];return`<span class="seat${rid?' taken':''}">${rid?esc(nm(rid)):'frei'}${rid&&actAs.includes(rid)&&!past?` <button class="x" data-leave="${esc(rid)}" aria-label="austragen">✕</button>`:''}</span>`}).join('')}</div>
      ${past?'':`<div class="btns">${left?kidsNoRide.filter(id=>id!==r.driverId).map(id=>`<button class="ghost" data-join="${esc(id)}">${esc(nm(id).split(' ')[0])} fährt mit</button>`).join(''):''}${mineR||perms.includes('termine')?`<button class="ghost del" data-delride>Fahrt löschen</button>`:''}</div>`}
    </div>`}).join('')}
    ${past||!myIds.length||myIds.every(id=>er.some(r=>r.driverId===id))?'':`<details class="sub"><summary class="addsum">＋ Ich fahre und habe Plätze frei</summary><form class="grid rideform" data-offer>
      ${myIds.length>1?`<label>Fahrer<select name="drv">${myIds.map(id=>`<option value="${esc(id)}">${esc(nm(id))}</option>`).join('')}</select></label>`:''}
      <label>Freie Plätze<select name="seats">${[1,2,3,4,5,6,7].map(k=>`<option${k===3?' selected':''}>${k}</option>`).join('')}</select></label>
      <label>Abfahrt<input name="time" type="time"></label>
      <label class="full">Treffpunkt<input name="from" maxlength="60" placeholder="z. B. Parkplatz Stadthalle"></label>
      <label class="full">Hinweis<input name="note" maxlength="120" placeholder="z. B. nur Hinfahrt"></label>
      <label class="full"><button class="pri" type="submit">Fahrt anbieten</button></label></form></details>`}
  </details>`;
  // Bring- und Helferlisten
  const eb=bring.filter(b=>b.eventId===e.id),openB=eb.reduce((x,b)=>x+Math.max(0,(b.qty||1)-(b.takers||[]).length),0);
  const who0=myIds[0]||actAs[0]||'';
  const bl=kind=>eb.filter(b=>(b.kind||'bring')===kind).map(b=>{const t=b.takers||[],left=(b.qty||1)-t.length,im=t.includes(who0);return`<li data-bring="${esc(b.id)}" class="${left?'':'done'}">
      <div class="bt"><b>${esc(b.text)}</b><span class="pill ${left?'':'ok'}">${t.length}/${b.qty||1}</span>${t.length?`<div class="small">${esc(t.map(nm).filter(Boolean).join(', '))}</div>`:''}</div>
      ${past||!who0?'':im?`<button class="ghost" data-drop="${esc(who0)}">Austragen</button>`:left?`<button class="pri sm" data-take="${esc(who0)}">${kind==='help'?'Ich helfe':'Bringe ich mit'}</button>`:''}
      ${!past&&(myIds.includes(b.by)||perms.includes('termine'))?`<button class="x" data-delbring aria-label="Eintrag löschen">✕</button>`:''}</li>`}).join('');
  const lb=bl('bring'),lh=bl('help');
  const bringHtml=`<details data-x="b"${openX[e.id+'b']?' open':''}><summary>🧺 Mitbringen &amp; Helfen <span class="pill">${eb.length?(openB?`${openB} offen`:'alles vergeben'):'leer'}</span></summary>
    ${lh?`<h4 class="lh">Helfer</h4><ul class="blist">${lh}</ul>`:''}${lb?`<h4 class="lh">Mitbringen</h4><ul class="blist">${lb}</ul>`:''}
    ${!eb.length?'<p class="small">Noch nichts eingetragen. Zum Beispiel Kuchen, Getränke, Fahrdienst oder Aufbau.</p>':''}
    ${past||!(myIds.length||perms.includes('termine'))?'':`<form class="addb" data-addb><select name="kind" aria-label="Art"><option value="bring">Mitbringen</option><option value="help">Helfer</option></select><input name="text" maxlength="60" placeholder="z. B. Kuchen" required aria-label="Was wird gebraucht?"><select name="qty" aria-label="Anzahl">${[1,2,3,4,5,6,8,10].map(k=>`<option>${k}</option>`).join('')}</select><button class="pri" type="submit">+</button></form>`}
  </details>`;
  const place=e.place?`<a href="https://www.openstreetmap.org/search?query=${encodeURIComponent(e.place)}" target="_blank" rel="noopener">${esc(e.place)}</a>`:'';
  const u=past?'':until(d);
  const remind=!(d<today())&&!e.cancelled&&perms.includes('termine')&&by.offen.length?`<button class="link" data-remind>📋 Erinnerung kopieren</button>`:'';
  return`<article class="ev${d<today()?' past':''}${e.cancelled?' cancel':''}${u==='heute'||u==='morgen'?' soon':''}" data-ev="${esc(e.id)}">
  <div class="date"><div class="w">${WD[d.getDay()]}</div><div class="d">${d.getDate()}</div><div class="m">${MO[d.getMonth()]}</div>${e.time?`<div class="t">${esc(e.time)}</div>`:''}</div>
  <div class="head">
    <div class="tags"><span class="tag t-${esc(String(e.type).toLowerCase())}">${esc(e.type)}</span>${e.cancelled?'<span class="tag t-x">Fällt aus</span>':''}${u&&!e.cancelled?`<span class="when">${u}</span>`:''}</div>
    <h3>${esc(e.title||e.type)}</h3>
    <div class="meta">${[esc(tNames(et).join(', ')),place].filter(Boolean).join(' · ')}</div>
    ${e.meet||e.end?`<div class="tm">${e.meet?`<span>Treffen <b>${esc(e.meet)}</b></span>`:''}${e.time?`<span>Beginn <b>${esc(e.time)}</b></span>`:''}${e.end?`<span>Ende <b>${esc(e.end)}</b></span>`:''}</div>`:''}
  </div>
  <div class="body">
    ${e.note?`<div class="note2">${esc(e.note)}</div>`:''}
    <div class="cnt" aria-hidden="true"><i style="width:${w('ja')};background:var(--yes)"></i><i style="width:${w('vielleicht')};background:var(--may)"></i><i style="width:${w('nein')};background:var(--no)"></i></div>
    <div class="sum"><span class="s-yes">${rel.some(m=>coachAt(m,e))?`<b>${by.ja.filter(x=>!coachAt(x.m,e)).length}</b> Spieler · <b>${by.ja.filter(x=>coachAt(x.m,e)).length}</b> Trainer`:`<b>${by.ja.length}</b>`} dabei</span><span class="s-may"><b>${by.vielleicht.length}</b> vielleicht</span><span class="s-no"><b>${by.nein.length}</b> abgesagt</span><span><b>${by.offen.length}</b> offen</span></div>
    ${ansRows}
    <details data-x="w"${openX[e.id+'w']?' open':''}><summary>👥 Wer kommt? <span class="pill">${by.ja.length} von ${rel.length}</span></summary><div class="who">
      <div><h4>Dabei</h4><ul>${li(by.ja)}</ul></div><div><h4>Vielleicht</h4><ul>${li(by.vielleicht)}</ul></div>
      <div><h4>Abgesagt</h4><ul>${li(by.nein)}</ul></div><div><h4>Noch keine Antwort</h4><ul>${li(by.offen)}</ul></div>
    </div></details>
    ${ridesHtml}${bringHtml}
    ${past?'':`<div class="evfoot">${remind}<button class="link" data-ics>📅 In den Kalender</button></div>`}
  </div></article>`;
}
// Kalenderdatei (.ics) für einen oder alle angezeigten Termine
function icsFor(list){
  const p=n=>String(n).padStart(2,'0'),x=t=>String(t||'').replace(/[\\,;]/g,m=>'\\'+m).replace(/\n/g,'\\n');
  const now=new Date(),stamp=`${now.getUTCFullYear()}${p(now.getUTCMonth()+1)}${p(now.getUTCDate())}T${p(now.getUTCHours())}${p(now.getUTCMinutes())}00Z`;
  const ev=list.map(e=>{const d=e.date.replace(/-/g,'');let a,b;
    const st=e.meet||e.time;
    if(st){const at=t=>{const [h,m]=t.split(':').map(Number),x=pd(e.date);x.setHours(h,m,0,0);return x},f=x=>`${x.getFullYear()}${p(x.getMonth()+1)}${p(x.getDate())}T${p(x.getHours())}${p(x.getMinutes())}00`;
      const s0=at(st);let en;if(e.end){en=at(e.end);if(en<=s0)en.setDate(en.getDate()+1)}else{en=at(e.time||st);en.setMinutes(en.getMinutes()+(e.type==='Training'?90:120))}
      // Ende über Mitternacht landet so automatisch am Folgetag
      a=`DTSTART;TZID=Europe/Berlin:${f(s0)}`;b=`DTEND;TZID=Europe/Berlin:${f(en)}`}
    else{const n=pd(e.date);n.setDate(n.getDate()+1);a=`DTSTART;VALUE=DATE:${d}`;b=`DTEND;VALUE=DATE:${n.getFullYear()}${p(n.getMonth()+1)}${p(n.getDate())}`}
    return['BEGIN:VEVENT',`UID:${e.id}@teamkabine`,`DTSTAMP:${stamp}`,a,b,`SUMMARY:${x((e.title||e.type)+(tNames(e.teams).length?' ('+tNames(e.teams).join(', ')+')':''))}`,e.place?`LOCATION:${x(e.place)}`:'',(e.note||e.meet)?`DESCRIPTION:${x([e.meet?'Treffen '+e.meet+(e.time?', Beginn '+e.time:''):'',e.note||''].filter(Boolean).join('\n'))}`:'','END:VEVENT'].filter(Boolean).join('\r\n')});
  const tz=['BEGIN:VTIMEZONE','TZID:Europe/Berlin','BEGIN:DAYLIGHT','TZOFFSETFROM:+0100','TZOFFSETTO:+0200','TZNAME:CEST','DTSTART:19700329T020000','RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU','END:DAYLIGHT','BEGIN:STANDARD','TZOFFSETFROM:+0200','TZOFFSETTO:+0100','TZNAME:CET','DTSTART:19701025T030000','RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU','END:STANDARD','END:VTIMEZONE'];
  const txt=['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//Teamkabine//DE','CALSCALE:GREGORIAN',...tz,...ev,'END:VCALENDAR'].join('\r\n');
  const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([txt],{type:'text/calendar'}));a.download=list.length===1?`termin-${list[0].date}.ics`:'teamkabine-termine.ics';document.body.appendChild(a);a.click();setTimeout(()=>{URL.revokeObjectURL(a.href);a.remove()},500);
}
let busy=false;
async function act(body,ok){
  if(busy)return null;busy=true;
  try{const j=await api(body);if(ok)toast(ok);await refresh();return j}
  catch(e){toast(e.msg);if(e.status===403)refresh();return null}
  finally{busy=false}
}
function answer(evId,mid,patch){
  if(!mid)return;
  const cur=answers.find(a=>a.eventId===evId&&a.memberId===mid)||{};
  if(patch.status!==undefined&&patch.status===cur.status)return;
  if(patch.comment!==undefined&&patch.comment===(cur.comment||''))return;
  act({action:'answer',eventId:evId,memberId:mid,...patch},patch.status?ST[patch.status]+' gespeichert':'Kommentar gespeichert');
}
function confirmBtn(b,fn,label){
  if(b.dataset.armed){fn();return}
  const old=b.textContent;b.dataset.armed='1';b.textContent=label||'Wirklich?';
  setTimeout(()=>{if(b.isConnected){delete b.dataset.armed;b.textContent=old}},4000);
}
async function register(code,name,teamIds,errEl,extra){
  errEl.textContent='';
  try{const asChild=extra?.asChildOf;const j=await api({action:'register',invite:code,name,teams:teamIds,player:extra?.player!==false,coach:extra?.coach||[],...(asChild?{asChildOf:asChild}:{})},asChild?{vs:''}:{tokens:[],vs:''});
    tokens.push(j.token);saveTokens();tokMap[j.id]=j.token;me=j.id;ls.set('rhf-me',me);toast('Willkommen, '+name+'!');await refresh();return true}
  catch(e){errEl.textContent=e.msg;return false}
}
document.addEventListener('click',async ev=>{
  const tr=ev.target.closest('tr[data-editinv]');if(tr){invEdit=invItems.find(i=>i.id===tr.dataset.editinv)||null;renderInv();$('#f-item').scrollIntoView({block:'start'});return}
  const b=ev.target.closest('button');if(!b)return;
  const art=b.closest('[data-ev]'),prof=b.closest('[data-mid]');
  if(b.dataset.gate){setGate(b.dataset.gate)}
  else if(b.dataset.view){setView(b.dataset.view)}
  else if(b.dataset.ans&&art){const r=b.closest('[data-mid]');answer(art.dataset.ev,r.dataset.mid,{status:b.dataset.ans})}
  else if(b.hasAttribute('data-savecm')&&art){const r=b.closest('[data-mid]');answer(art.dataset.ev,r.dataset.mid,{comment:r.querySelector('[data-cm]').value.trim()})}
  else if(b.dataset.join&&art)act({action:'joinRide',rideId:b.closest('[data-ride]').dataset.ride,memberId:b.dataset.join},'Mitfahrt eingetragen');
  else if(b.dataset.leave&&art)act({action:'leaveRide',rideId:b.closest('[data-ride]').dataset.ride,memberId:b.dataset.leave},'Ausgetragen');
  else if(b.hasAttribute('data-delride'))confirmBtn(b,()=>act({action:'deleteRide',rideId:b.closest('[data-ride]').dataset.ride},'Fahrt gelöscht'),'Wirklich löschen?');
  else if(b.dataset.take)act({action:'takeBring',id:b.closest('[data-bring]').dataset.bring,memberId:b.dataset.take},'Eingetragen, danke!');
  else if(b.dataset.drop)act({action:'dropBring',id:b.closest('[data-bring]').dataset.bring,memberId:b.dataset.drop},'Ausgetragen');
  else if(b.hasAttribute('data-delbring'))confirmBtn(b,()=>act({action:'deleteBring',id:b.closest('[data-bring]').dataset.bring},'Eintrag gelöscht'),'Löschen?');
  else if(b.hasAttribute('data-remind')&&art){const e=events.find(x=>x.id===art.dataset.ev);if(!e)return;const d=pd(e.date),am=new Set(answers.filter(a=>a.eventId===e.id&&a.status).map(a=>a.memberId));
    const open=rel_(e).filter(m=>!am.has(m.id)).map(m=>m.name);
    copy(`${e.title||e.type} am ${WD[d.getDay()]}, ${d.getDate()}. ${MO[d.getMonth()]}${e.meet?' (Treffen '+e.meet+')':e.time?' um '+e.time:''}${e.place?' ('+e.place+')':''}: Bitte in der Teamkabine zu- oder absagen! Noch offen: ${open.join(', ')}. ${location.origin+location.pathname.replace(/[^/]*$/,'')}`)}
  else if(b.hasAttribute('data-ics')&&art){const e=events.find(x=>x.id===art.dataset.ev);if(e)icsFor([e])}
  else if(b.id==='ics-all'){const t0=today();icsFor(events.filter(e=>pd(e.date)>=t0&&visibleEv(e)).sort((a,b)=>a.date.localeCompare(b.date)))}
  else if(b.dataset.cout)act({action:'invCheckout',id:b.dataset.cout},'Als mitgenommen eingetragen');
  else if(b.dataset.cret)act({action:'invReturn',id:b.dataset.cret},'Zurückgebracht, danke!');
  else if(b.dataset.team!==undefined){team=b.dataset.team;teamSet=true;render()}
  else if(b.id==='past'){showPast=!showPast;b.setAttribute('aria-pressed',showPast);b.textContent=showPast?'Nur kommende':'Vergangene zeigen';render()}
  else if(b.dataset.tok!==undefined&&prof){const id=prof.dataset.mid;shown[id]=!shown[id];render()}
  else if(b.dataset.copytok)copy(tokenFor(b.dataset.copytok));
  else if(b.hasAttribute('data-delme')&&prof)confirmBtn(b,async()=>{const id=prof.dataset.mid;const r=await act({action:'deleteMe',memberId:id},'Profil gelöscht');if(r){tokens=tokens.filter(t=>t!==tokMap[id]);saveTokens();delete tokMap[id];refresh()}},'Wirklich alles löschen?');
  else if(b.id==='rs-check'||b.id==='rs-apply'){const out=$('#rs-out'),file=$('#rs-file').files[0];if(!file){out.textContent='Bitte zuerst die Sicherungsdatei auswählen.';return}
    let bk;try{const txt=await file.text();bk=JSON.parse(txt.slice(txt.indexOf('{')))}catch(e){out.textContent='Die Datei lässt sich nicht lesen. Ist es eine speicher.php der Teamkabine?';return}
    const backup={};['schema','teams','events','members','answers','invites','rides','bring','inventory'].forEach(k=>{if(bk[k]!==undefined)backup[k]=bk[k]});
    const apply=b.id==='rs-apply';let j;try{j=await api({action:'restoreMerge',backup,apply})}catch(e){out.textContent=e.msg;return}
    const a=j.added||{},L=[['members','Mitglieder'],['teams','Mannschaften'],['events','Termine'],['answers','Antworten'],['rides','Fahrten'],['bring','Mitbring-Einträge'],['inventory','Gegenstände Material']];
    const list=L.filter(([k])=>a[k]).map(([k,l])=>`${a[k]} ${l}`).join(', ');
    if(!apply){out.innerHTML=list?`In der Sicherung fehlen im aktuellen Stand: <b>${esc(list)}</b>.<div class="btns" style="margin-top:8px"><button class="pri" type="button" id="rs-apply">Jetzt übernehmen</button></div>`:'Die Sicherung enthält nichts, was im aktuellen Stand fehlt.'}
    else{out.innerHTML=list?`Übernommen: <b>${esc(list)}</b>. Eine Sicherungskopie des vorherigen Stands liegt im Ordner daten.`:'Nichts zu übernehmen.';toast('Daten übernommen');await refresh();if(perms.includes('material'))loadInv()}}
  else if(b.id==='dup-merge'){confirmBtn(b,async()=>{const j=await act({action:'mergeDuplicates',apply:true});if(j)toast(j.merged+' doppelte Termine zusammengeführt')},'Wirklich zusammenführen?')}
  else if(b.hasAttribute('data-mpar')){const id=b.closest('[data-rmid]').dataset.rmid;editPar=editPar===id?'':id;render()}
  else if(b.hasAttribute('data-mtok')){const id=b.closest('[data-rmid]').dataset.rmid,m=members.find(x=>x.id===id);confirmBtn(b,async()=>{const j=await act({action:'resetToken',memberId:id});if(!j)return;
    const url=location.origin+location.pathname.replace(/[^/]*$/,'');const bis=new Date(j.expires*1000).toLocaleDateString('de-DE');newTok={id,text:`Dein neuer Zugang zur Teamkabine (${m.name}):\n${url}#anmelden=${fmtCode(j.code)}\n\nEinfach auf den Link tippen, dann bist du angemeldet. Alternativ auf der Seite „Schon angemeldet“ diesen Code eingeben: ${fmtCode(j.code)}\n\nDer Link gilt nur einmal und bis zum ${bis}. Bitte nicht weitergeben.`};render()},'Alter Code wird ungültig. Sicher?')}
  else if(b.id==='tok-copy')copy($('#tok-text').value);
  else if(b.id==='tok-close'){newTok={};render()}
  else if(b.hasAttribute('data-mteams')){const id=b.closest('[data-rmid]').dataset.rmid;editMem=editMem===id?'':id;render()}
  else if(b.id==='wa-copy')copy($('#wa-text').value);
  else if(b.id==='adm-ev-more'){evAllOpen=!evAllOpen;render()}
  else if(b.dataset.sub){admSub=b.dataset.sub;ss.set('rhf-sub',admSub);render();window.scrollTo({top:$('#v-adm').getBoundingClientRect().top+scrollY-8})}
  else if(b.id==='ev-new'){$('#f-ev').hidden=false;b.hidden=true;$('#e-date').focus()}
  else if(b.id==='ev-cancel'){$('#f-ev').hidden=true;$('#ev-new').hidden=false}
  else if(b.hasAttribute('data-editev')){const id=b.closest('[data-eid]').dataset.eid;editEv=editEv===id?'':id;render()}
  else if(b.dataset.delev)confirmBtn(b,()=>act({action:'deleteEvent',id:b.dataset.delev},'Termin gelöscht'));
  else if(b.dataset.delmem)confirmBtn(b,()=>act({action:'deleteMember',id:b.dataset.delmem},'Mitglied entfernt'));
  else if(b.hasAttribute('data-rent')){const li=b.closest('[data-tid]');act({action:'renameTeam',id:li.dataset.tid,name:li.querySelector('input').value.trim()},'Mannschaft umbenannt')}
  else if(b.hasAttribute('data-delteam')){const li=b.closest('[data-tid]');confirmBtn(b,()=>act({action:'deleteTeam',id:li.dataset.tid},'Mannschaft gelöscht'),'Wirklich löschen?')}
  else if(b.dataset.role){const li=b.closest('[data-rmid]'),m=members.find(x=>x.id===li.dataset.rmid);if(!m)return;const r=b.dataset.role,cur=m.roles||[];
    const roles=cur.includes(r)?cur.filter(x=>x!==r):[...cur,r];
    if(r==='vorstand'&&cur.includes(r)&&myIds.includes(m.id)&&!admin)confirmBtn(b,()=>act({action:'setRoles',memberId:m.id,roles},'Rolle entfernt'),'Eigene Rolle Abteilungsleitung wirklich abgeben?');
    else act({action:'setRoles',memberId:m.id,roles},cur.includes(r)?'Rolle entfernt':'Rolle vergeben')}
  else if(b.dataset.unlink)confirmBtn(b,()=>act({action:'unlinkChild',childId:b.dataset.unlink,parentId:b.dataset.par},'Verknüpfung gelöst'),'Wirklich lösen?');
  else if(b.dataset.invnote){editInv=editInv===b.dataset.invnote?'':b.dataset.invnote;render()}
  else if(b.dataset.delinv)act({action:'deleteInvite',code:b.dataset.delinv},'Code gelöscht');
  else if(b.dataset.copyinv)copy(fmtCode(b.dataset.copyinv));
  else if(b.id==='copy-inv')copy(invites.map(i=>fmtCode(i.code)).join('\n'));
  else if(b.id==='imp-go'&&impRows.length){const j=await (async()=>{try{return await api({action:'import',items:impRows},{url:'inventory-api.php'})}catch(e){toast(e.msg);return null}})();
    if(j){toast(j.created+' neu, '+(j.updated||0)+' ergänzt');$('#imp-info').textContent=`${j.created} neu angelegt, ${j.updated||0} ergänzt`+(j.skipped.length?`, ${j.skipped.length} unverändert`:'')+(j.errors.length?`, fehlerhaft: ${j.errors.join(', ')}`:'')+'.';impRows=[];$('#imp-go').hidden=true;$('#imp-file').value='';loadInv()}}
  else if(b.id==='co-go'||b.id==='co-force'){const body={action:'checkout',id:invEdit.id,memberId:$('#co-mid').value||null,name:$('#co-name').value.trim(),due:$('#co-due').value,confirm:b.id==='co-force'};
    try{await api(body,{url:'inventory-api.php'});toast('Als mitgenommen eingetragen');invEdit=null;await loadInv()}
    catch(e){if(e.status===409&&e.warn){$('#co-warn').innerHTML=`<div class="warn">${esc(e.warn)}</div>`;b.id='co-force';b.textContent='Trotzdem mitnehmen'}else $('#item-err').textContent=e.msg}}
  else if(b.id==='co-ret')invAct({action:'return',id:invEdit.id},'Zurückgebracht');
  else if(b.id==='inv-new'){invEdit={};renderInv();$('#f-item').scrollIntoView({block:'start'})}
  else if(b.dataset.editinv){invEdit=invItems.find(i=>i.id===b.dataset.editinv)||null;renderInv();$('#f-item').scrollIntoView({block:'start'})}
  else if(b.id==='inv-cancel'){invEdit=null;renderInv()}
  else if(b.id==='inv-retire')confirmBtn(b,()=>invAct({action:'retire',id:invEdit.id},'Ausgesondert'),'Wirklich aussondern?');
  else if(b.dataset.restoreinv)invAct({action:'restore',id:b.dataset.restoreinv},'Wieder im Bestand');
  else if(b.dataset.freesize){invF={...invF,size:b.dataset.freesize,asg:'free'};renderInv()}
  else if(b.id==='inv-reset'){invF={cat:'',size:'',asg:'',loc:'',cond:'',q:'',old:false};renderInv()}
  else if(b.id==='adm-logout'){try{await api({action:'adminLogout'})}catch(e){}sess=vs='';ss.set('rhf-sess','');ss.set('rhf-vs','');showGate();setGate('adm');toast('Abgemeldet')}
  else if(b.dataset.rmlogin)confirmBtn(b,()=>act({action:'removeLogin',memberId:b.dataset.rmlogin},'Verwaltungs-Zugang gelöscht'),'Wirklich löschen?');
  else if(b.id==='logout')confirmBtn(b,()=>{tokens=[];saveTokens();me='';ls.set('rhf-vs','');ls.set('rhf-me','');tokMap={};setView('list');showGate();setGate('reg')},'Abmelden? Ohne Zugangscode kommst du nicht zurück.');
});
document.addEventListener('toggle',ev=>{const d=ev.target;if(d.tagName==='DETAILS'&&d.dataset.x){const a=d.closest('[data-ev]');if(a)openX[a.dataset.ev+d.dataset.x]=d.open}},true);
document.addEventListener('keydown',ev=>{if(ev.key==='Enter'&&ev.target.matches('[data-cm]')){ev.preventDefault();ev.target.parentElement.querySelector('[data-savecm]').click()}});
document.addEventListener('change',ev=>{if(ev.target.id==='teamsel'){team=ev.target.value;teamSet=true;render();return}if(ev.target.id==='imp-file'){readImport(ev.target.files[0]);return}if(ev.target.dataset.invf){const k=ev.target.dataset.invf;invF[k]=ev.target.type==='checkbox'?ev.target.checked:ev.target.value;renderInv();return}if(ev.target.id==='me'){me=ev.target.value;ls.set('rhf-me',me);render()}});
document.addEventListener('change',ev=>{const r=ev.target;if(r.matches?.('[data-pl]')){const f=r.closest('form'),tq=f&&f.querySelector('.tq');if(tq)tq.hidden=r.value!=='1'}});
document.addEventListener('submit',async ev=>{
  const f=ev.target;ev.preventDefault();
  if(f.id==='g-reg'){const pl=plVal(f),tp=pl?teamPick(f):{teams:[],coach:[]};register($('#r-code').value,$('#r-name').value.trim(),tp.teams,$('#r-err'),{player:pl,coach:tp.coach})}
  else if(f.id==='f-reg2'){const asChildOf=myIds.length&&$('#r2-child').checked?($('#l-parent').value||myIds[0]):null;
    if(await register($('#r2-code').value,$('#r2-name').value.trim(),tPicked(f),$('#r2-err'),{asChildOf})){f.reset();tBoxes('#r2-teams',[])}}
  else if(f.id==='f-mail'){const v=$('#m-mail').value.trim();await act({action:'setRemindEmail',memberId:myIds[0],email:v},v?'E-Mail gespeichert':'E-Mail gelöscht')}
  else if(f.id==='f-link'){$('#l-err').textContent='';try{await api({action:'linkChild',parentId:$('#l-parent').value||myIds[0],childToken:$('#l-code').value.trim()});f.reset();toast('Kind verknüpft');refresh()}catch(e){$('#l-err').textContent=e.msg}}
  else if(f.id==='g-token'){const t=$('#t-code').value.trim().toLowerCase();$('#t-err').textContent='';
    // Kurzer Einmal-Code aus einem Anmeldelink (z. B. AB12-CD34)?
    if(/^[a-z0-9]{4}-?[a-z0-9]{4}$/.test(t)){try{await redeem(t)}catch(e){$('#t-err').textContent=e.msg}return}
    try{const j=await api(null,{tokens:[t],vs:''});if(!(j.me||[]).length)throw{msg:'Code unbekannt.'};if(!tokens.includes(t))tokens.push(t);saveTokens();refresh()}catch(e){$('#t-err').textContent=e.status===401?'Diesen Zugangscode gibt es nicht.':e.msg}}
  else if(f.id==='g-vs'){const v=$('#g-vscode').value,err=$('#gv-err');err.textContent='';
    try{const j=await api({action:'checkAdmin'},{vs:v,sess:''});sess=j.session;ss.set('rhf-sess',sess);f.reset();await refresh();toast('Notfallzugang aktiv')}catch(e){err.textContent=e.msg}}
  else if(f.hasAttribute('data-mparform')){const id=f.closest('[data-rmid]').dataset.rmid;editPar='';const pick=sel=>[...f.querySelectorAll(sel+' input:checked')].map(i=>i.value);act({action:'editMember',memberId:id,name:f.querySelector('[data-n]').value.trim(),player:plVal(f),guardians:pick('[data-pg]'),children:pick('[data-c]')},'Gespeichert')}
  else if(f.hasAttribute('data-mtform')){const id=f.closest('[data-rmid]').dataset.rmid;editMem='';act({action:'setMemberTeams',memberId:id,...teamPick(f)},'Mannschaften gespeichert')}
  else if(f.hasAttribute('data-evedit')){const g=k=>f.querySelector(`[name=${k}]`);const id=f.closest('[data-eid]').dataset.eid;editEv='';
    act({action:'updateEvent',id,type:g('type').value,teams:tPicked(f),date:g('date').value,time:g('time').value,meet:g('meet').value,end:g('end').value,title:g('title').value.trim(),place:g('place').value.trim(),note:g('note').value.trim(),cancelled:g('cancelled').checked},'Termin geändert')}
  else if(f.hasAttribute('data-offer')){const art=f.closest('[data-ev]'),g=k=>f.querySelector(`[name=${k}]`);
    act({action:'offerRide',eventId:art.dataset.ev,driverId:g('drv')?g('drv').value:myIds[0],seats:+g('seats').value,time:g('time').value,from:g('from').value.trim(),note:g('note').value.trim()},'Fahrt eingetragen, danke!')}
  else if(f.hasAttribute('data-addb')){const art=f.closest('[data-ev]'),g=k=>f.querySelector(`[name=${k}]`);
    act({action:'addBring',eventId:art.dataset.ev,kind:g('kind').value,text:g('text').value.trim(),qty:+g('qty').value},'Eintrag hinzugefügt')}
  else if(f.id==='f-item'){const g=k=>f.querySelector(`[name=${k}]`).value.trim();
    const body={action:invEdit&&invEdit.id?'update':'create',inventoryNumber:g('nr'),category:g('cat')||'Rollschuhe',name:g('name'),size:g('size'),color:g('color'),assignedName:g('aname'),condition:g('cond'),location:g('loc')||'Turnhalle',assignedMemberId:g('asg')||null,notes:g('notes')};
    if(invEdit&&invEdit.id)body.id=invEdit.id;
    const keepOpen=ev.submitter&&ev.submitter.id==='inv-save-next';
    const ok=await invAct(body,invEdit&&invEdit.id?'Gespeichert':'Erfasst',true);
    if(ok&&keepOpen){invEdit={category:body.category,size:'',condition:body.condition,location:body.location};renderInv();f.querySelector('[name=nr]').focus()}}
  else if(f.id==='g-adm'){const err=$('#a-err');err.textContent='';
    try{const j=await api({action:'adminLogin',user:$('#a-user').value,password:$('#a-pw').value},{sess:'',vs:''});sess=j.session;ss.set('rhf-sess',sess);f.reset();await refresh();toast('Willkommen, '+j.name)}catch(e){err.textContent=e.msg}}
  else if(f.hasAttribute('data-login')){act({action:'setLogin',memberId:f.dataset.login,user:f.querySelector('[data-lu]').value.trim(),password:f.querySelector('[data-lp]').value},'Verwaltungs-Zugang gespeichert')}
  else if(f.hasAttribute('data-upd')){const id=f.closest('[data-mid]').dataset.mid;act({action:'updateMe',memberId:id,name:f.querySelector('[data-n]').value.trim(),player:plVal(f),...teamPick(f)},'Profil gespeichert')}
  else if(f.id==='f-team'){const r=await act({action:'addTeam',name:$('#t-name').value.trim()},'Mannschaft angelegt');if(r)$('#t-name').value=''}
  else if(f.id==='f-wa'){const tr=$('#wa-kind').value==='tr',fam=$('#wa-kind').value==='fam',par=$('#wa-kind').value==='par',kids=fam?+$('#wa-kids').value:0;
    const child=par?members.find(m=>m.id===$('#wa-child').value):null;
    const j=await act({action:'createInvites',count:1+kids,note:$('#wa-note').value.trim()||(fam?'WhatsApp Familie':par?('Elternteil'+(child?' von '+child.name:'')).slice(0,60):tr?'WhatsApp Trainer':'WhatsApp Spieler'),...(child?{forChild:child.id}:{}),...(tr?{role:'trainer'}:{})});if(!j)return;
    const c=j.codes.map(fmtCode),url=location.origin+location.pathname.replace(/[^/]*$/,''),exp=(invites.find(i=>i.code===j.codes[0])||{}).expires,bis=exp?new Date(exp*1000).toLocaleDateString('de-DE'):'';
    const L=[`Hallo! Wir haben jetzt unsere eigene App: die Teamkabine, für Training, Termine und alles rund um die Abteilung.`,'',`Warum eine eigene App? Sie gehört der Abteilung selbst und läuft auf unserer eigenen Vereinsseite. Es gibt keine Werbung und kein Tracking, und deine Daten werden nicht weitergegeben. Sie dienen nur der Organisation in unserer Abteilung. Dein Profil und deine Antworten kannst du jederzeit selbst löschen.`,'',`So meldest du dich an:`,'',
      `1. Tippe auf diesen Link. Dein Einladungscode ist darin schon enthalten, du musst ihn nicht abschreiben:`,`   ${url}?code=${c[0]}`,`   (Falls das Feld doch leer ist, gib diesen Code ein: ${c[0]})`];
    if(par){L.splice(L.length,0,`2. Bei „Für wen nutzt du die App?“ wähle „Nur für mein Kind oder als Helfer“. Gib dann deinen eigenen Namen ein, nicht den deines Kindes.`,'',child?`Du wirst dabei automatisch mit dem Account von ${child.name} verknüpft und kannst gleich für ${child.name.split(' ')[0]} zu- und absagen.`:`Wir verknüpfen dich anschließend mit dem Account deines Kindes, dann kannst du für dein Kind zu- und absagen.`,...(child?[]:['',`Es geht auch ohne uns: Dein Kind hat ja schon einen Account. Dort tippt es unter „Mein Profil“ auf „Zugangscode für weiteres Gerät“ und schickt dir den Code. Du gibst ihn bei dir unter „Mein Profil“ > „Kind verknüpfen“ ein, fertig.`]))}
    else if(fam){L.push(`2. Bei „Für wen nutzt du die App?“ wähle „Nur für mein Kind oder als Helfer“, außer du spielst oder trainierst selbst. Gib dann deinen eigenen Namen ein.`,`3. Tippe auf „Mein Profil“ und dann unten auf „Weitere Person anmelden“. Gib dort den Code deines Kindes und seinen Namen ein, wähle seine Gruppe und lass „Das ist mein Kind“ angehakt.`);
      c.slice(1).forEach((k,i)=>L.push(`   Code für ${kids>1?(i+1)+'. Kind':'dein Kind'}: ${k}`));
      L.push('',`Hat dein Kind schon einen eigenen Account in der Teamkabine? Dann brauchst du für dieses Kind keinen Code von uns: Dein Kind tippt in seinem Account unter „Mein Profil“ auf „Zugangscode für weiteres Gerät“ und schickt dir den Code. Du gibst ihn bei dir unter „Mein Profil“ > „Kind verknüpfen“ ein.`)}
    else if(tr){L.push(`2. Bei „Für wen nutzt du die App?“ wähle „Für mich: Ich spiele oder trainiere selbst“. Gib deinen Namen ein und hake unter „Ich trainiere“ deine Gruppen an. Spielst du irgendwo selbst mit, hake diese Gruppe unter „Ich spiele in“ an.`,`3. Du bekommst dabei automatisch die Rolle Trainerin bzw. Trainer. Tippe danach auf „Mein Profil“ und lege unter „Zugang zur Verwaltung“ einen Benutzernamen und ein Passwort fest.`,`4. Mit diesen Daten meldest du dich auf der Verwaltungsseite an:`,`   ${url}admin.html`,'',`Dort legst du Termine an, erzeugst Einladungen und ordnest Mitglieder den Gruppen zu.`)}
    else L.push(`2. Bei „Für wen nutzt du die App?“ wähle „Für mich: Ich spiele oder trainiere selbst“. Gib dann deinen Namen ein und hake unter „Ich spiele in“ deine Gruppe an.`);
    L.push('',`Danach kannst du bei jedem Training und Termin mit einem Klick zu- oder absagen.`,`Jeder Code gilt nur einmal${bis?' und bis zum '+bis:''}. Bitte nicht weitergeben.`);
    const txt=L.join('\n');$('#wa-text').value=txt;$('#wa-open').href='https://wa.me/?text='+encodeURIComponent(txt);$('#wa-out').hidden=false;copy(txt)}
  else if(f.dataset.invnoteform){const c=f.dataset.invnoteform;editInv='';act({action:'setInviteNote',code:c,note:f.querySelector('[data-n]').value.trim()},'Notiz gespeichert')}
  else if(f.id==='f-inv'){const j=await act({action:'createInvites',count:+$('#i-n').value,note:$('#i-note').value.trim()});if(j)toast(j.codes.length+(j.codes.length>1?' Codes erzeugt':' Code erzeugt'))}
  else if(f.id==='f-ev'){
    const base={type:$('#e-type').value,teams:tPicked(f),time:$('#e-time').value,meet:$('#e-meet').value,end:$('#e-end').value,title:$('#e-title').value.trim(),place:$('#e-place').value.trim(),note:$('#e-note').value.trim()};
    const d0=pd($('#e-date').value),rep=+$('#e-rep').value,list=[];
    for(let i=0;i<=rep;i++){const d=new Date(d0);d.setDate(d.getDate()+7*i);list.push({...base,date:ymd(d)})}
    const before=new Set(events.map(e=>e.id));
    const j=await act({action:'addEvents',events:list},rep?(rep+1)+' Termine gespeichert':'Termin gespeichert');
    if(j){f.reset();tBoxes('#e-teams',[]);$('#e-date').value=ymd(today());f.hidden=true;$('#ev-new').hidden=false;
      events.filter(e=>!before.has(e.id)).forEach(e=>{const li=document.querySelector(`#adm-ev [data-eid="${e.id}"]`);if(li)li.classList.add('new')});
      $('#adm-ev-h').scrollIntoView({behavior:'smooth',block:'start'})}
  }
});
$('#e-date').value=ymd(today());
// ---- Erinnerung per Push-Mitteilung ----
const PUSH_OK='serviceWorker' in navigator&&'PushManager' in window&&'Notification' in window;
const IOS=/iPhone|iPad|iPod/.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1);
let pushSub=null,pushBusy=false,pushStarted=false,pushErr='';
const subJson=x=>{const j=x.toJSON();return{endpoint:j.endpoint,p256dh:j.keys.p256dh,auth:j.keys.auth}};
const b64key=k=>{const s=atob(k.replace(/-/g,'+').replace(/_/g,'/')+'='.repeat((4-k.length%4)%4));return Uint8Array.from(s,c=>c.charCodeAt(0))};
async function pushInit(){if(pushStarted||ADMIN)return;pushStarted=true;
  if(PUSH_OK)try{const reg=await navigator.serviceWorker.register('sw.js');pushSub=await reg.pushManager.getSubscription();
    // Bei jedem Start auffrischen, damit neu verknüpfte Kinder mit erinnert werden.
    if(pushSub&&Notification.permission==='granted')api({action:'pushSubscribe',sub:subJson(pushSub)}).catch(()=>{})}catch(e){}
  pushUI()}
function pushUI(){const box=$('#push-box');if(!box)return;let h;
  if(!PUSH_OK)h=`<p class="hint">${IOS?'Auf dem iPhone geht das nur, wenn die Teamkabine auf dem Home-Bildschirm liegt: In Safari unten auf „Teilen“ tippen, dann auf „Zum Home-Bildschirm“. Danach die Teamkabine über das neue Symbol öffnen und hier die Erinnerung einschalten.':'Dieser Browser kann leider keine Mitteilungen empfangen.'}</p>`;
  else if(Notification.permission==='denied')h=`<p class="hint"><b>Mitteilungen sind für die Teamkabine blockiert.</b><br>${IOS?'iPhone: Einstellungen > Mitteilungen > Teamkabine > „Mitteilungen erlauben“ einschalten.':/Android/.test(navigator.userAgent)?'Android: Oben links neben der Adresse auf das Symbol tippen > Berechtigungen > Benachrichtigungen > Zulassen. Danach die Seite neu laden.':'Am Computer: Links neben der Adresse auf das Symbol (Schloss oder Regler) klicken > Benachrichtigungen > Zulassen. Danach die Seite neu laden.'}<br>Oder du nutzt die Erinnerung per E-Mail unten.</p>`;
  else if(pushSub)h='<p><b>Die Erinnerung ist auf diesem Gerät eingeschaltet.</b></p><div class="btns"><button class="ghost" id="push-test">Test-Mitteilung senden</button><button class="ghost" id="push-off">Ausschalten</button></div>';
  else h='<div class="btns"><button class="pri" id="push-on">Erinnerung einschalten</button></div>';
  box.innerHTML=h+(pushErr?`<p class="err" style="margin-top:8px">${esc(pushErr)}</p>`:'')}
$('#m-test').addEventListener('click',async()=>{try{await api({action:'mailTest',memberId:myIds[0]});toast('Test-E-Mail verschickt')}catch(e){toast(e.msg)}});
$('#push-box').addEventListener('click',async ev=>{const b=ev.target.closest('button');if(!b||pushBusy)return;pushBusy=true;
  let step='';pushErr='';
  try{if(b.id==='push-on'){step='Erlaubnis';const p=await Notification.requestPermission();if(p!=='granted'){pushUI();return}
      step='Hintergrunddienst';const reg=await Promise.race([navigator.serviceWorker.register('sw.js').then(()=>navigator.serviceWorker.ready),new Promise((_,no)=>setTimeout(()=>no(new Error('sw.js lädt nicht')),10000))]);
      step='Schlüssel vom Server';const k=await api(null,{url:'api.php?action=pushKey'});
      step='Anmeldung beim Mitteilungsdienst des Browsers';const opt={userVisibleOnly:true,applicationServerKey:b64key(k.key)};
      try{pushSub=await reg.pushManager.subscribe(opt)}catch(e){
        // Alte Anmeldung mit anderem Schlüssel? Dann abmelden und neu versuchen.
        const old=await reg.pushManager.getSubscription();if(!old)throw e;await old.unsubscribe();pushSub=await reg.pushManager.subscribe(opt)}
      step='Speichern auf dem Server';await api({action:'pushSubscribe',sub:subJson(pushSub)});toast('Erinnerung eingeschaltet')}
    else if(b.id==='push-off'){if(pushSub){await api({action:'pushUnsubscribe',endpoint:pushSub.endpoint}).catch(()=>{});await pushSub.unsubscribe().catch(()=>{})}pushSub=null;toast('Erinnerung ausgeschaltet')}
    else if(b.id==='push-test'){await api({action:'pushTest',endpoint:pushSub.endpoint});toast('Test-Mitteilung verschickt')}}
  catch(e){const why=e.msg||((e.name&&e.name!=='Error'?e.name+': ':'')+(e.message||String(e)));
    pushErr=`Das hat nicht geklappt (Schritt: ${step}). Grund: ${why}`+(/push service|AbortError|NotAllowed/i.test(why)?' Tipp: Im Brave-Browser muss unter Einstellungen > Datenschutz „Google-Dienste für Push-Nachrichten verwenden“ eingeschaltet sein. In privaten Fenstern geht es nie.':'');toast('Das hat nicht geklappt. Den Grund siehst du unter „Erinnerung“.')}
  finally{pushBusy=false;pushUI()}});
function waSync(){$('#wa-kind [data-vw]').hidden=$('#wa-kind [data-vw]').disabled=!perms.includes('verwaltung');if($('#wa-kind').value==='tr'&&!perms.includes('verwaltung'))$('#wa-kind').value='pl';const k=$('#wa-kind').value;$('#wa-kids-wrap').hidden=k!=='fam';$('#wa-child-wrap').hidden=k!=='par'||!perms.includes('verwaltung');if(k==='par'&&perms.includes('verwaltung'))$('#wa-child').innerHTML='<option value="">(später selbst verknüpfen)</option>'+[...members].filter(m=>m.player!==false).sort((a,b)=>String(a.name).localeCompare(String(b.name),'de')).map(m=>`<option value="${esc(m.id)}">${esc(m.name)}</option>`).join('')}
$('#wa-kind').addEventListener('change',waSync);
$('#r-pq').addEventListener('change',()=>{$('#r-tq').hidden=$('#r-pq input:checked').value!=='1';$('#r-name').placeholder=$('#r-pq input:checked').value==='1'?'Dein Name (so sehen ihn die anderen)':'Dein eigener Name, nicht der deines Kindes'});
// Einladungscode aus dem Link übernehmen und sofort aus der Adresszeile entfernen (nicht in Verlauf, Lesezeichen, Screenshots).
const qp=new URLSearchParams(location.search),inv=qp.get('code');if(inv){$('#r-code').value=inv;qp.delete('code');try{history.replaceState(null,'',location.pathname+(qp.toString()?'?'+qp:'')+location.hash)}catch(e){}}
async function redeem(code){const j=await api({action:'redeemHandover',code},{tokens:[],vs:''});tokens=[...new Set([...tokens,j.token])];saveTokens();toast('Angemeldet');await refresh()}
// Einmal-Anmeldelink (#anmelden=CODE, der #-Teil geht nie an den Server)
if(location.hash.startsWith('#anmelden=')){const c=decodeURIComponent(location.hash.slice(10));try{history.replaceState(null,'',location.pathname+location.search)}catch(e){}
  redeem(c).catch(e=>{refresh().then(()=>toast(e.msg||'Anmeldelink ungültig'))})}
else refresh();
// Alle 60 Sekunden auffrischen, nur wenn die Seite sichtbar ist; beim Zurückkehren sofort.
setInterval(()=>{if(loaded&&!document.hidden&&!busy&&!document.activeElement?.matches('input,select'))refresh()},60000);
document.addEventListener('visibilitychange',()=>{if(!document.hidden&&loaded)refresh()});

let impRows=[];
function parseCsv(text){
  text=text.replace(/^\uFEFF/,'');const first=text.split(/\r?\n/)[0]||'';const d=(first.match(/;/g)||[]).length>=(first.match(/,/g)||[]).length?';':',';
  const rows=[];let row=[],cur='',q=false;
  for(let i=0;i<text.length;i++){const c=text[i];
    if(q){if(c==='"'){if(text[i+1]==='"'){cur+='"';i++}else q=false}else cur+=c}
    else if(c==='"')q=true;else if(c===d){row.push(cur);cur=''}else if(c==='\n'||c==='\r'){if(c==='\r'&&text[i+1]==='\n')i++;row.push(cur);rows.push(row);row=[];cur=''}else cur+=c}
  if(cur||row.length){row.push(cur);rows.push(row)}
  return rows.filter(r=>r.some(x=>x.trim()));
}
function readImport(file){
  impRows=[];$('#imp-go').hidden=true;if(!file)return;
  const fr=new FileReader();fr.onload=()=>{const rows=parseCsv(String(fr.result));const head=(rows.shift()||[]).map(h=>h.trim().toLowerCase());
    const col=(...n)=>head.findIndex(h=>n.some(x=>h.startsWith(x)));
    const c={nr:col('inventarn','nummer','nr'),cat:col('kategor'),name:col('bezeich','name','modell'),size:col('größe','groesse','gr'),cond:col('zustand'),color:col('farbe'),aname:col('zugeordnet','kind','klammer'),loc:col('standort','lagerort','ort'),notes:col('notiz','bemerk')};
    if(c.nr<0||c.name<0){$('#imp-info').textContent='Spalten Inventarnummer und Bezeichnung nicht gefunden.';return}
    const g=(r,k)=>c[k]>=0?String(r[c[k]]||'').trim():'';
    impRows=rows.map(r=>({inventoryNumber:g(r,'nr'),category:g(r,'cat')||'Rollschuhe',name:g(r,'name'),size:g(r,'size'),condition:(g(r,'cond')||'gut').toLowerCase(),location:g(r,'loc')||'Turnhalle',notes:g(r,'notes'),color:g(r,'color'),assignedName:g(r,'aname')})).filter(r=>r.inventoryNumber);
    const known=new Set(invItems.map(i=>String(i.inventoryNumber).toLowerCase())),dup=impRows.filter(r=>known.has(r.inventoryNumber.toLowerCase())).length;
    $('#imp-info').textContent=`${impRows.length} Zeilen gelesen`+(dup?`, davon ${dup} schon vorhanden (dort werden nur leere Felder wie Farbe und Name ergänzt)`:'')+'.';$('#imp-go').hidden=!impRows.length};
  fr.readAsText(file,'utf-8');
}
// ---- Material (Inventar) ----
const COND=['neu','gut','gebraucht','defekt'];
const invWho=(i,byId)=>i.assignedMemberId?((byId[i.assignedMemberId]||{}).name||''):(i.assignedName||'');
let invLogs=[];
const LOG_L={create:'angelegt',update:'geändert',retire:'ausgemustert',restore:'wieder aufgenommen',checkout:'mitgenommen',return:'zurückgegeben',import:'Liste importiert'};
function renderInvLog(){const byId=Object.fromEntries(members.map(m=>[m.id,m.name]));$('#inv-log').innerHTML=invLogs.length?invLogs.map(l=>`<li><small>${esc(new Date(l.at*1000).toLocaleString('de-DE',{dateStyle:'short',timeStyle:'short'}))} · ${esc(l.by==='notfall'?'Notfallzugang':(byId[l.by]||(l.by?'gelöschtes Mitglied':'unbekannt')))}</small><span>${l.nr?'<b>'+esc(l.nr)+'</b> ':''}${esc(LOG_L[l.act]||l.act)}${l.note?' · '+esc(l.note):''}</span></li>`).join(''):'<li><small>Noch keine Einträge.</small></li>'}
async function loadInv(){try{const j=await api(null,{url:'inventory-api.php'});invItems=j.inventory||[];invLogs=j.log||[];renderInv();renderInvLog()}catch(e){$('#inv-list').innerHTML=`<li><small>${esc(e.msg)}</small></li>`}}
async function invAct(body,ok,close){
  if(busy)return false;busy=true;$('#item-err').textContent='';
  try{await api(body,{url:'inventory-api.php'});toast(ok);if(close!==false)invEdit=null;await loadInv();return true}
  catch(e){if(invEdit)$('#item-err').textContent=e.msg;else toast(e.msg);return false}finally{busy=false}
}
function nextInvNo(){let pre='R-',max=0;for(const i of invItems){const m=/^(.*?)(\d+)$/.exec(i.inventoryNumber||'');if(m&&+m[2]>=max){max=+m[2];pre=m[1]}}return pre+String(max+1).padStart(3,'0')}
const sizeSort=(a,b)=>(parseFloat(a)||999)-(parseFloat(b)||999)||String(a).localeCompare(String(b),'de');
function renderInv(){
  if(!$('#v-mat'))return;
  const byId=Object.fromEntries(members.map(m=>[m.id,m]));
  const act_=invItems.filter(i=>!i.retired),uniq=k=>[...new Set(act_.map(i=>i[k]).filter(Boolean))];
  const cats=uniq('category').sort(),sizes=uniq('size').sort(sizeSort),locs=[...new Set(['Turnhalle',...uniq('location')])];
  const opt=(v,l,sel)=>`<option value="${esc(v)}"${sel===v?' selected':''}>${esc(l)}</option>`;
  $('#inv-filters').innerHTML=`
    <label>Kategorie<select data-invf="cat">${opt('','Alle',invF.cat)}${cats.map(c=>opt(c,c,invF.cat)).join('')}</select></label>
    <label>Größe<select data-invf="size">${opt('','Alle',invF.size)}${sizes.map(c=>opt(c,c,invF.size)).join('')}</select></label>
    <label>Zuordnung<select data-invf="asg">${opt('','Alle',invF.asg)}${opt('free','Nicht zugeordnet',invF.asg)}${opt('set','Zugeordnet',invF.asg)}</select></label>
    <label>Standort<select data-invf="loc">${opt('','Alle',invF.loc)}${locs.map(c=>opt(c,c,invF.loc)).join('')}</select></label>
    <label>Zustand<select data-invf="cond">${opt('','Alle',invF.cond)}${COND.map(c=>opt(c,c,invF.cond)).join('')}</select></label>
    <label>Suche<input data-invf="q" value="${esc(invF.q)}" placeholder="Nr., Name, Notiz"></label>
    <label class="check full"><input type="checkbox" data-invf="old"${invF.old?' checked':''}> Ausgesonderte zeigen</label>`;
  // freie Größen je Kategorie (Rollschuhe zuerst)
  const free={};for(const i of act_)if(!i.assignedMemberId&&!i.assignedName&&i.condition!=='defekt'){const k=i.category||'Sonstiges';(free[k]=free[k]||{});free[k][i.size||'ohne Größe']=(free[k][i.size||'ohne Größe']||0)+1}
  const fk=Object.keys(free).sort((a,b)=>(b==='Rollschuhe')-(a==='Rollschuhe')||a.localeCompare(b,'de'));
  $('#inv-free').innerHTML=fk.length?fk.map(k=>`<p class="small" style="margin:8px 0 4px"><b>${esc(k)}</b></p><div class="roles">${Object.keys(free[k]).sort(sizeSort).map(sz=>`<button class="chip" data-freesize="${esc(sz==='ohne Größe'?'':sz)}">${esc(sz)}: ${free[k][sz]}</button>`).join('')}</div>`).join(''):'<p class="small">Alles ist zugeordnet oder noch nichts erfasst.</p>';
  const q=invF.q.toLowerCase();
  const list=invItems.filter(i=>(invF.old?true:!i.retired)&&(!invF.cat||i.category===invF.cat)&&(!invF.size||i.size===invF.size)&&(!invF.loc||i.location===invF.loc)&&(!invF.cond||i.condition===invF.cond)
    &&(!invF.asg||(invF.asg==='free'?!invWho(i,byId):!!invWho(i,byId)))&&(!q||[i.inventoryNumber,i.name,i.color,i.notes,invWho(i,byId)].join(' ').toLowerCase().includes(q)))
    .sort((a,b)=>sizeSort(a.size||'',b.size||'')||String(a.inventoryNumber).localeCompare(String(b.inventoryNumber),'de',{numeric:true}));
  $('#inv-count').textContent=`${list.length} von ${act_.length} Gegenständen`;
  // Tabelle wie die Liste am Schrank: nach Größe gruppiert, rechts der Name
  let html='',last=null;
  for(const i of list){const grp=(i.category||'')+'|'+(i.size||'');
    if(last!==null&&grp!==last)html+='<tr class="gap"><td colspan="5"></td></tr>';last=grp;
    const who=invWho(i,byId),linked=!!i.assignedMemberId,note=[i.location&&i.location!=='Turnhalle'&&i.location!=='mitgenommen'?i.location:'',i.notes,i.condition&&i.condition!=='gut'?i.condition:''].filter(Boolean).join(' · ');
    html+=`<tr data-editinv="${esc(i.id)}" class="${i.retired?'ret':''}${i.condition==='defekt'?' def':''}"><td class="nr">${esc(i.inventoryNumber)}</td><td class="sz">${esc(i.size)}</td><td class="md"><b>${esc(i.name)}</b>${i.color?` <small>${esc(i.color)}</small>`:''}${i.category&&i.category!=='Rollschuhe'?`<br><small>${esc(i.category)}</small>`:''}</td><td class="nt">${esc(note)}${i.retired?' (ausgesondert)':''}</td><td class="nm">${who?esc(who)+(linked?' ✓':''):''}${i.checkout?`<span class="out">mitgenommen${i.checkout.memberId||i.checkout.name?' von '+esc(i.checkout.memberId?(byId[i.checkout.memberId]||{}).name||'':i.checkout.name):''}</span>`:''}</td></tr>`}
  $('#inv-list').innerHTML=list.length?`<div class="itab-wrap"><table class="itab"><thead><tr><th>Nr.</th><th>Gr.</th><th>Modell / Farbe</th><th>Notiz</th><th>Name</th></tr></thead><tbody>${html}</tbody></table></div>`:'<p class="small">Keine passenden Gegenstände.</p>';
  // Formular
  const f=$('#f-item'),e=invEdit;f.hidden=!e;$('#inv-new').hidden=!!e;
  if(e){const kids=[...members].sort((a,b)=>(a.player===false)-(b.player===false)||String(a.name).localeCompare(String(b.name),'de'));
    $('#item-h').textContent=e.id?'Gegenstand bearbeiten':'Neuer Gegenstand';
    f.querySelector('[name=nr]').value=e.inventoryNumber||nextInvNo();
    f.querySelector('[name=cat]').value=e.category||'Rollschuhe';
    f.querySelector('[name=name]').value=e.name||'';
    f.querySelector('[name=size]').value=e.size||'';f.querySelector('[name=color]').value=e.color||'';f.querySelector('[name=aname]').value=e.assignedName||'';
    f.querySelector('[name=cond]').innerHTML=COND.map(c=>opt(c,c,e.condition||'gut')).join('');
    f.querySelector('[name=loc]').value=e.location||'Turnhalle';
    f.querySelector('[name=asg]').innerHTML=opt('','niemand (frei)',e.assignedMemberId||'')+kids.map(m=>opt(m.id,m.name+(m.player===false?' (spielt nicht)':''),e.assignedMemberId||'')).join('');
    f.querySelector('[name=notes]').value=e.notes||'';
    const kidsOpt=opt('','– aus der App wählen –','')+kids.map(m=>opt(m.id,m.name,'')).join('');
    const co=e.checkout,coWho=co?(co.memberId?(byId[co.memberId]||{}).name:co.name):'';
    $('#inv-co').innerHTML=!e.id?'':co?`<b>Mitgenommen</b> für ${esc(coWho||'?')} seit ${new Date(co.at*1000).toLocaleDateString('de-DE')}${co.due?`, Rückgabe geplant ${esc(new Date(co.due).toLocaleDateString('de-DE'))}`:''}.<div class="btns"><button class="pri" type="button" id="co-ret">Zurück­gegeben</button></div>`
      :`<b>Mitnehmen</b> <span class="small">(Standort wird „mitgenommen“, die feste Zuordnung bleibt)</span>
      <div class="grid" style="margin-top:8px"><label>Für Kind in der App<select id="co-mid">${kidsOpt}</select></label><label>oder Name<input id="co-name" maxlength="60" value="${esc(e.assignedMemberId?'':e.assignedName||'')}"></label><label>Rückgabe geplant (optional)<input id="co-due" type="date"></label></div>
      <div id="co-warn"></div><div class="btns"><button class="ghost" type="button" id="co-go">Mitnehmen</button></div>`;
    if(!co&&e.assignedMemberId)$('#co-mid').value=e.assignedMemberId;
    $('#inv-retire').hidden=!e.id;$('#inv-save-next').hidden=!!e.id;
    $('#dl-cat').innerHTML=[...new Set(['Rollschuhe','Schläger','Helm','Knieschoner','Ellbogenschoner','Handschuhe','Torwartausrüstung',...cats])].map(c=>`<option value="${esc(c)}">`).join('');
    $('#dl-loc').innerHTML=locs.map(c=>`<option value="${esc(c)}">`).join('');}
}
}
