// Run with Node 22+ and CELCO_TEST_FIXTURE from tests/fixture.ps1.
import { spawn, spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, promises as fs } from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { setTimeout as delay } from 'node:timers/promises';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const manifest = process.env.CELCO_TEST_FIXTURE;
if (!manifest) throw new Error('Set CELCO_TEST_FIXTURE to the isolated fixture manifest.');
const php = process.env.CELCO_QA_PHP || 'php';
const browser = process.env.CELCO_QA_BROWSER ||
    path.join(process.env['ProgramFiles(x86)'] || 'C:/Program Files (x86)', 'Microsoft/Edge/Application/msedge.exe');
if (!existsSync(browser)) throw new Error('Set CELCO_QA_BROWSER to an installed Chromium or Edge executable.');
const tempRoot = await fs.realpath(os.tmpdir());
const temp = await fs.mkdtemp(path.join(tempRoot,'celco-browser-'));
const site = path.join(temp,'site');
const profile = path.join(temp,'profile');
const username = 'browser-' + randomBytes(5).toString('hex');
const password = randomBytes(18).toString('hex');
const children = [];
let client;
let browserControl;
const failures = [];
const checked = (result, label) => {
    if (result) console.log('PASS ' + label);
    else {
        console.error('FAIL ' + label);
        failures.push(label);
    }
};
async function until(work, label, timeout = 12000) {
    const deadline = Date.now() + timeout;
    let reason;
    do {
        try { const result = await work(); if (result) return result; }
        catch (error) { reason = error.message; }
        await delay(80);
    } while (Date.now() < deadline);
    throw new Error(label + (reason ? ' (' + reason + ')' : ''));
}
function start(program, args) {
    const p = spawn(program, args, {windowsHide:true, stdio:'ignore', env:process.env});
    children.push(p);
    return p;
}
async function freePort() {
    const socket = net.createServer();
    await new Promise((resolve,reject)=>socket.once('error',reject).listen(0,'127.0.0.1',resolve));
    const port = socket.address().port;
    await new Promise(resolve=>socket.close(resolve));
    return port;
}
async function devtools(url, onEvent=()=>{}) {
    const socket = new WebSocket(url);
    await new Promise((resolve,reject) => {
        socket.addEventListener('open',resolve,{once:true});
        socket.addEventListener('error',reject,{once:true});
    });
    let seq = 0;
    const calls = new Map();
    socket.addEventListener('message', event => {
        const data = JSON.parse(event.data);
        if (data.id && calls.has(data.id)) {
            const {resolve,reject,timer} = calls.get(data.id);
            clearTimeout(timer);
            calls.delete(data.id);
            if (data.error) reject(new Error(data.error.message));
            else resolve(data.result);
        } else if (data.method) onEvent(data);
    });
    return {
        send(method, params={}) {
            const id=++seq;
            return new Promise((resolve,reject)=>{
                const timer=setTimeout(()=>{calls.delete(id);reject(new Error('DevTools timed out on '+method));},15000);
                calls.set(id,{resolve,reject,timer});
                socket.send(JSON.stringify({id,method,params}));
            });
        },
        close() { socket.close(); },
    };
}

try {
    const seed = spawnSync(php, [path.join(root,'tests/browser_fixture.php'),temp], {
        cwd:root, encoding:'utf8', windowsHide:true,
        env:{...process.env,CELCO_QA_USER:username,CELCO_QA_PASSWORD:password},
    });
    if (seed.status !== 0) throw new Error('Fixture setup failed. ' + seed.stderr);
    const ids = JSON.parse(seed.stdout);
    await fs.mkdir(site);
    await Promise.all(['api','assets','auth','includes','layouts','modules'].map(name=>
        fs.cp(path.join(root,name),path.join(site,name),{recursive:true})));
    await Promise.all(['config','vendor','storage/logs','sessions'].map(name=>fs.mkdir(path.join(site,name),{recursive:true})));
    await fs.copyFile(path.join(root,'config/app.php'),path.join(site,'config/app.php'));
    await fs.copyFile(path.join(root,'index.php'),path.join(site,'index.php'));
    await fs.writeFile(path.join(site,'vendor/autoload.php'),"<?php require " + JSON.stringify(path.join(root,'vendor/autoload.php').replaceAll('\\','/')) + ";");
    // The temporary web process only receives the guarded fixture DSN. Never copy config/db.php or .env.
    await fs.writeFile(path.join(site,'config/db.php'), `<?php
$fixture = json_decode(file_get_contents(getenv('CELCO_TEST_FIXTURE')),true,flags:JSON_THROW_ON_ERROR);
$dir = realpath($fixture['directory']);
if (!$dir || strcasecmp(dirname($dir),realpath(sys_get_temp_dir())) !== 0 ||
    !preg_match('/^celco-qa-[a-f0-9]{32}$/D',basename($dir)) ||
    realpath(getenv('CELCO_TEST_FIXTURE')) !== realpath($dir . '/fixture.json') ||
    $fixture['database'] !== 'celco_ims_test' || $fixture['host'] !== '127.0.0.1' ||
    !is_int($fixture['port']) || $fixture['port'] < 1024 || $fixture['port'] > 65535 || $fixture['port'] === 3306) {
    throw new RuntimeException('Invalid test fixture.');
}
$pdo = new PDO('mysql:host=127.0.0.1;port='.$fixture['port'].';charset=utf8mb4',$fixture['user'],$fixture['password'],
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
if (strcasecmp(realpath($pdo->query('SELECT @@datadir')->fetchColumn()),realpath($dir.'/data')) !== 0) {
    throw new RuntimeException('Incorrect test server.');
}
$pdo->exec('USE celco_ims_test');
unset($fixture);
`);
    const port = await freePort();
    const base = 'http://127.0.0.1:' + port + '/';
    start(php,['-d','session.save_path='+path.join(site,'sessions'),'-S','127.0.0.1:'+port,'-t',site]);
    await until(async()=> (await fetch(base+'auth/login.php')).ok,'PHP did not start');
    const anonymous = await fetch(base+'modules/materials/index.php', {redirect:'manual'});
    checked(anonymous.status === 303 && anonymous.headers.get('location')?.endsWith('/auth/login.php'),'protected page redirects an anonymous visitor');
    checked((await fetch(base+'api/notifications.php')).status === 401,'protected API requires a session');
    const anonymousStock = await fetch(base+'modules/stock-transactions/index.php',{redirect:'manual'});
    checked(anonymousStock.status===303 && anonymousStock.headers.get('location')?.endsWith('/auth/login.php'),
        'stock transactions redirects an anonymous visitor to sign in');
    const loginPage = await fetch(base+'auth/login.php');
    const initialCookie = loginPage.headers.getSetCookie()[0].split(';')[0];
    const token = (await loginPage.text()).match(/name="csrf" value="([^"]+)"/)?.[1];
    const loggedIn = await fetch(base+'auth/login.php', {method:'POST', redirect:'manual',
        headers:{cookie:initialCookie}, body:new URLSearchParams({username:username+'-requester',password,csrf:token})});
    const userCookie = loggedIn.headers.getSetCookie()[0]?.split(';')[0];
    checked(loggedIn.status===303 && Boolean(userCookie) && userCookie!==initialCookie,'successful login rotates the session ID');
    const userHeaders = {cookie:userCookie};
    checked((await fetch(base+'modules/users/index.php',{headers:userHeaders})).status===403,'requester cannot open user administration');
    checked((await fetch(base+'modules/stock-transactions/index.php',{headers:userHeaders})).status===403,
        'requester without stock-operation permissions cannot open stock transactions');
    checked((await fetch(base+'modules/requisitions/index.php?id='+ids.request,{headers:userHeaders})).status===403,'requester cannot read another account’s request');
    checked((await fetch(base+'modules/reports/document.php?type=REQUISITION&template=mrs&format=pdf&id='+ids.request,{headers:userHeaders})).status===403,'paper PDF enforces requisition ownership');
    checked((await fetch(base+'api/request.php?id='+ids.request,{headers:userHeaders})).status===403,'issuance API checks permission independently');
    checked((await fetch(base+'modules/notifications/index.php',{method:'POST',headers:userHeaders,
        body:new URLSearchParams({action:'all',csrf:'expired'})})).status===403,'state change with an invalid CSRF token is rejected');
    start(browser,['--headless=new','--no-first-run','--disable-background-networking','--disable-sync',
        '--remote-debugging-port=0','--remote-debugging-address=127.0.0.1','--user-data-dir='+profile,
        '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1','about:blank']);
    const debuggerPort = await until(async()=>{
        const info=await fs.readFile(path.join(profile,'DevToolsActivePort'),'utf8');
        return Number(info.split(/\r?\n/)[0]);
    },'The browser did not open its local DevTools port',25000);
    const debug='http://127.0.0.1:'+debuggerPort;
    const version=await (await fetch(debug+'/json/version')).json();
    browserControl=await devtools(version.webSocketDebuggerUrl);
    const targets=await (await fetch(debug+'/json/list')).json();
    const tab=targets.find(page=>page.type==='page' && page.url==='about:blank');
    const issues=[];
    const responses=new Map();
    client=await devtools(tab.webSocketDebuggerUrl, ({method,params})=>{
        if (method==='Runtime.exceptionThrown') {
            const d=params.exceptionDetails;
            issues.push('JavaScript exception in '+(d.url || '(document)')+' line '+(d.lineNumber+1)+': '+(d.exception?.description || d.text));
        }
        if (method==='Network.responseReceived' && params.response.url.startsWith(base)) {
            const {url,status}=params.response;
            responses.set(url,status);
            if (status>=400) issues.push('HTTP '+status+' '+url.slice(base.length));
        }
    });
    await Promise.all(['Page.enable','Runtime.enable','Network.enable'].map(m=>client.send(m)));
    const evaluate=async expression=>{
        const r=await client.send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});
        if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description || r.exceptionDetails.text);
        return r.result.value;
    };
    const viewport=(width,height)=>client.send('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
    const navigate=async relative=>{
        const url=base+relative;
        await client.send('Page.navigate',{url});
        await until(()=>evaluate('location.href==='+JSON.stringify(url)+' && document.readyState==="complete"'),'Page failed to load '+relative);
        return (await evaluate('({heading:document.querySelector("main h1")?.textContent ?? "", width:innerWidth, content:document.documentElement.scrollWidth, workspace:!!window.CelcoUI && !!document.querySelector("#main-content")})'));
    };
    await viewport(1366,900);
    await navigate('auth/login.php');
    await evaluate('document.querySelector("[name=username]").value='+JSON.stringify(username)+';document.querySelector("[name=password]").value='+JSON.stringify(password)+';document.querySelector("form").requestSubmit();true');
    await until(()=>evaluate('location.pathname.includes("/dashboard/") && document.readyState==="complete" && !!window.CelcoUI'),'Sign-in did not reach the dashboard');
    await navigate('modules/users/index.php');
    checked(await evaluate('document.querySelector("main h1")?.textContent==="Users & Roles" && document.querySelector("main nav[aria-label=\\"User administration sections\\"] a[href*=\\"section=roles\\"]")'),
        'Users and Roles share one administration page');
    await navigate('modules/users/index.php?section=roles');
    checked(await evaluate('document.querySelector("main nav[aria-label=\\"User administration sections\\"] a.btn-primary")?.href.includes("section=roles") && document.querySelector("main table")'),
        'combined page switches to the roles list');
    const legacyRoles=await evaluate('fetch(location.origin+"/modules/roles/index.php?new=1").then(response=>response.url)');
    checked(legacyRoles.includes('/modules/users/index.php?') && legacyRoles.includes('section=roles'),
        'old Roles links redirect into Users & Roles');
    await navigate('modules/reports/index.php?report=audit-trail');
    checked(await evaluate('document.querySelector("main h2")?.textContent==="Audit Trail Report" && document.querySelector("main input[name=q]") && [...document.querySelectorAll("main table th")].some(th=>th.textContent==="Details")'),
        'audit trail is searchable and available as a report');
    const legacyAudit=await evaluate('fetch(location.origin+"/modules/audit-logs/index.php").then(response=>response.url)');
    checked(legacyAudit.includes('/modules/reports/index.php?report=audit-trail'),
        'old Audit trail links redirect into Reports');
    const dashboard='modules/dashboard/index.php';
    for (const width of [1366,390]) {
        await viewport(width,width===390?844:900);
        const dimensions=await navigate(dashboard);
        checked(dimensions.workspace && dimensions.content<=width+1, width+'px authenticated dashboard ('+dimensions.content+'px document)');
        checked(await evaluate('typeof Chart==="function" && [...document.querySelectorAll("canvas[data-chart]")].length>0 && [...document.querySelectorAll("canvas[data-chart]")].every(c=>!!Chart.getChart(c))'), width+'px populated Chart.js charts');
        if (width===390) {
            await evaluate('document.querySelector("[data-menu-toggle]").click()');
            checked(await evaluate('document.body.classList.contains("menu-open") && !document.querySelector(".sidebar-overlay").hidden && document.querySelector("[data-menu-toggle]").getAttribute("aria-expanded")==="true"'),'mobile navigation opens');
            await evaluate('document.querySelector("#workspace-menu [data-menu-close]").click()');
            checked(await evaluate('!document.body.classList.contains("menu-open") && document.querySelector(".sidebar-overlay").hidden && document.activeElement.matches("[data-menu-toggle]")'),'mobile navigation closes and restores focus');
        }
        await evaluate('document.querySelector("[data-dashboard-filter] select[name=warehouse_id]").value='+JSON.stringify(String(ids.warehouse))+';document.querySelector("[data-dashboard-filter]").requestSubmit();true');
        await until(()=>evaluate('location.search.includes("warehouse_id='+ids.warehouse+'") && !document.querySelector("#dashboard-results").hasAttribute("aria-busy")'),'Dashboard Fetch failed at '+width+'px');
        checked([...responses].some(([url,status])=>url.includes('/api/dashboard.php?') && status===200),width+'px dashboard Fetch response and DOM refresh');
    }
    await navigate('modules/categories/index.php');
    checked(await evaluate('document.querySelectorAll("#workspace-menu details").length===4 && [...document.querySelectorAll("#workspace-menu details")].filter(g=>g.open).length===1'),
        'sidebar groups collapse to the current module');
    await evaluate('Array.from(document.querySelectorAll("main a[data-open-dialog]")).find(a=>a.textContent.includes("Add record")).click();true');
    await until(()=>evaluate('document.querySelector("#record-dialog[open] form input[name=name]")!==null'),'Create form did not open in a modal');
    checked(await evaluate('(()=>{const r=document.querySelector("#record-dialog").getBoundingClientRect();return r.left>=0 && r.right<=innerWidth && r.top>=0 && r.bottom<=innerHeight})()'),
        'record modal fits the viewport');
    const modalCategory='Browser modal category '+username;
    await evaluate('const form=document.querySelector("#record-dialog form");form.elements.name.value='+JSON.stringify(modalCategory)+';form.querySelector("button[type=submit]").click();true');
    await until(()=>evaluate('document.querySelector("#decision-dialog[open]")!==null'),'Save confirmation modal did not open');
    await evaluate('document.querySelector("#decision-dialog [data-accept]").click();true');
    await until(()=>evaluate('document.querySelector("#record-dialog").open && document.querySelector("#record-dialog").innerText.includes('+JSON.stringify(modalCategory)+') && !document.querySelector(".record-content").hasAttribute("aria-busy")'),
        'Modal create did not return the saved record');
    checked(await evaluate('!!document.querySelector("#record-dialog .alert-success")'),
        'modal displays the saved status inside its visible content');
    checked(await evaluate('document.querySelector("#record-dialog").innerText.includes("Archive category")'),
        'saved record exposes its destructive action inside the modal');
    await evaluate('document.querySelector("#record-dialog button[data-destructive]").click();true');
    await until(()=>evaluate('document.querySelector("#decision-dialog[open]")!==null'),'Destructive confirmation modal did not open');
    checked(await evaluate('(()=>{const r=document.querySelector("#decision-dialog").getBoundingClientRect();return r.left>=0 && r.right<=innerWidth && r.top>=0 && r.bottom<=innerHeight})()'),
        'confirmation modal fits the viewport');
    await evaluate('document.querySelector("#decision-dialog button[value=cancel]").click();true');
    await until(()=>evaluate('!document.querySelector("#decision-dialog").open && document.querySelector("#record-dialog").innerText.includes("Archive category")'),
        'cancelling confirmation leaves the record unchanged');
    await evaluate('document.querySelector("#record-dialog button[data-destructive]").click();true');
    await until(()=>evaluate('document.querySelector("#decision-dialog[open]")!==null'),'Destructive confirmation modal did not reopen');
    await evaluate('document.querySelector("#decision-dialog [data-accept]").click();true');
    await until(()=>evaluate('document.querySelector("#record-dialog").innerText.includes("Reactivate category") && !document.querySelector(".record-content").hasAttribute("aria-busy")'),
        'Destructive action did not complete inside the modal');
    await evaluate('document.querySelector("#record-dialog").close();true');
    await until(()=>evaluate('!document.querySelector("#record-dialog").open && document.readyState==="complete"'),
        'Workspace did not refresh after closing the changed record modal');
    async function confirmOperation() {
        await until(()=>evaluate('document.querySelector("#decision-dialog").open'),'Confirmation did not open');
        await evaluate('document.querySelector("#decision-dialog [data-accept]").click();true');
    }
    const recordReady = selector => until(()=>evaluate('!document.querySelector(".record-content").hasAttribute("aria-busy") && !!document.querySelector('+JSON.stringify('#record-dialog[open] '+selector)+')'),'Missing record control '+selector);
    const clickRecord = selector => evaluate('document.querySelector('+JSON.stringify('#record-dialog '+selector)+').click();true');

    const importCode = 'IMPORT-' + username.slice(8);
    await navigate('modules/materials/index.php');
    for (const width of [901, 390]) {
        await viewport(width, 844);
        checked(await evaluate(`(() => {
            const button = document.querySelector('[data-material-results] .row-actions a');
            const label = document.createRange();
            label.selectNodeContents(button);
            return button.textContent === 'View' && label.getClientRects().length === 1
                && button.getBoundingClientRect().right <= button.closest('td').getBoundingClientRect().right;
        })()`), width + 'px material View label fits on one line inside its cell');
    }
    async function setMaterialFilter(name, value) {
        await evaluate(`(() => {
            const field = document.querySelector('[data-material-filters]').elements[${JSON.stringify(name)}];
            field.focus();
            field.value = ${JSON.stringify(String(value))};
            field.dispatchEvent(new Event(field.tagName === 'SELECT' ? 'change' : 'input', {bubbles:true}));
        })()`);
        await until(()=>evaluate('!document.querySelector("[data-material-results]").hasAttribute("aria-busy")'), 'Material filter did not finish');
    }
    await setMaterialFilter('active', '0');
    checked(await evaluate('document.querySelector("[data-material-count]").textContent.includes("26 records")'),
        'choosing Inactive immediately filters the materials');
    await setMaterialFilter('category', ids.category);
    checked(await evaluate('!!document.querySelector("[data-material-results] .empty-state")'),
        'category and status selections combine without submitting a form');
    await setMaterialFilter('category', ids.filterCategory);
    await setMaterialFilter('q', 'Z filter');
    await evaluate('document.querySelector("[data-material-results] .pagination-bar a").click()');
    await until(()=>evaluate('location.search.includes("page=2") && document.readyState==="complete" && document.querySelector(".pagination-bar small")?.textContent.includes("Page 2")'), 'Filtered material pagination did not open');
    checked(await evaluate('document.querySelector("[name=q]").value==="Z filter" && document.querySelector("[name=active]").value==="0" && document.querySelector("[name=category]").value===' + JSON.stringify(String(ids.filterCategory))),
        'paging keeps all three material filters selected');
    await setMaterialFilter('q', 'Z filter material 26');
    checked(await evaluate('document.activeElement.name==="q" && !location.search.includes("page=") && document.querySelector("main tbody").innerText.includes("Z filter material 26") && !document.querySelector("[data-material-filters] button")'),
        'typing finds a material across pages and keeps focus in Search');
    await setMaterialFilter('active', '1');
    await setMaterialFilter('active', '');
    checked(await evaluate('!new URL(location.href).searchParams.has("active") && document.querySelector("main tbody").innerText.includes("Z filter material 26")'),
        'clearing the status selection restores matching materials');
    await navigate('modules/materials/index.php?q=' + importCode);
    async function previewMaterialFile() {
        await evaluate('document.querySelector("main a[href$=\'materials/import.php\']").click();true');
        await recordReady('input[name=workbook]');
        const doc = await client.send('DOM.getDocument');
        const input = await client.send('DOM.querySelector',{nodeId:doc.root.nodeId,selector:'#record-dialog input[name=workbook]'});
        await client.send('DOM.setFileInputFiles',{nodeId:input.nodeId,files:[path.join(temp,'materials.xlsx')]});
        await clickRecord('button[value=preview]');
        await recordReady('input[name=preview_token]');
    }
    await previewMaterialFile();
    const mobilePreview = await evaluate(`(() => {
        const wrap = document.querySelector('#record-dialog .table-wrap');
        const labels = [...wrap.querySelectorAll('tbody tr:first-child .cell-label')];
        return wrap.scrollWidth <= wrap.clientWidth + 1 && labels.length === wrap.querySelectorAll('th').length
            && labels.every(label => label.getBoundingClientRect().width > 0);
    })()`);
    checked(mobilePreview, 'mobile import preview fits the dialog and labels every value');
    await clickRecord('button[value=confirm]');
    await confirmOperation();
    await recordReady('[data-flash=success]');
    checked(await evaluate('document.querySelector("#record-dialog").innerText.includes("Created 1, updated 0, unchanged 0")'),
        'catalog import shows the committed row counts');
    await clickRecord('[data-dismiss-record]');
    await until(()=>evaluate('document.querySelector("main tbody")?.innerText.includes('+JSON.stringify(importCode)+')'),
        'The confirmed material did not appear in the filtered catalog');
    await previewMaterialFile();
    checked(await evaluate('document.querySelector("#record-dialog .alert-warning li")?.textContent.includes("Material code already exists. (Row 2)") && !document.querySelector("#record-dialog button[value=confirm]")'),
        're-upload finds the saved material and explains why the duplicate cannot be imported');
    await clickRecord('[data-dismiss-record]');

    await viewport(1366,900);
    const unitCode='QA-'+username.slice(8);
    await navigate('modules/units/index.php?q='+unitCode);
    await evaluate('document.querySelector("main a[data-open-dialog]").click();true');
    await recordReady('input[name=code]');
    await evaluate('const unitForm=document.querySelector("#record-dialog form");unitForm.elements.code.value="M";unitForm.elements.name.value="Modal test unit";unitForm.querySelector("button[value=save]").click();true');
    await confirmOperation();
    await recordReady('[data-dialog-error]');
    checked(await evaluate('document.querySelector("#record-dialog input[name=name]").value==="Modal test unit"'),'validation error retains entered fields in the modal');
    await evaluate('document.querySelector("#record-dialog input[name=code]").value='+JSON.stringify(unitCode)+';true');
    await clickRecord('[value=save]');
    await confirmOperation();
    await recordReady('button[value=delete]');
    await clickRecord('a[href*="edit=1"]');
    await recordReady('input[name=name]');
    await evaluate('document.querySelector("#record-dialog input[name=name]").value="Revised modal unit";true');
    await clickRecord('[value=save]');
    await confirmOperation();
    await recordReady('[value=delete]');
    await clickRecord('[value=delete]');
    await until(()=>evaluate('document.querySelector("#decision-dialog").open'),'Delete confirmation did not open');
    checked(await evaluate('document.querySelector("#decision-detail").textContent.includes("Revised modal unit") && document.activeElement.value==="cancel"'),'delete identifies the edited record and focuses Cancel');
    await client.send('Input.dispatchKeyEvent',{type:'keyDown',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});
    await client.send('Input.dispatchKeyEvent',{type:'keyUp',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});
    await until(()=>evaluate('!document.querySelector("#decision-dialog").open && !!document.querySelector("#record-dialog[open] button[value=delete]")'),'Escape did not cancel deletion');
    await clickRecord('[value=delete]');
    await confirmOperation();
    await until(()=>evaluate('!document.querySelector("#record-dialog").open && document.readyState==="complete" && document.querySelector("main table")?.textContent.includes("No records found")'),'Deleted unit did not return to its filtered list');
    checked(await evaluate('new URL(location.href).searchParams.get("q")==='+JSON.stringify(unitCode)),'confirmed deletion preserves the originating list filter');

    await navigate('modules/stock-transactions/index.php?type=RECEIPT');
    await evaluate('document.querySelector("main a[data-open-dialog][href*=\'new=1\']").click();true');
    await recordReady('[data-lines-form]');
    const code='WIRE-'+username.slice(8);
    await evaluate('const search=document.querySelector("[data-material-search]");search.value='+JSON.stringify(code)+';search.dispatchEvent(new Event("input",{bubbles:true}));true');
    await until(()=>evaluate('[...document.querySelector("#record-dialog select[name$=\'[material_id]\']").options].some(o=>o.textContent.includes('+JSON.stringify(code)+'))'),'Receipt modal lookup did not find the fixture material');
    await evaluate('const form=document.querySelector("[data-lines-form]");form.elements["lines[0][material_id]"].value='+JSON.stringify(String(ids.material))+
        ';form.elements["lines[0][quantity]"].value="6";form.elements["lines[0][unit_cost]"].value="42.5";form.elements["lines[0][to_warehouse_id]"].value='+JSON.stringify(String(ids.warehouse))+
        ';form.querySelector("button[value=create]").click();true');
    await confirmOperation();
    await recordReady('article.panel');
    const receiptDetail=await evaluate('document.querySelector("#record-dialog").dataset.url');
    await viewport(820,800);
    checked(await evaluate(`(() => {
        const table = document.querySelector('#record-dialog article table');
        const headers = Array.from(table.tHead.rows[0].cells, cell => cell.textContent);
        const cells = table.tBodies[0].rows[0].cells;
        const cost = cells[4].lastChild;
        const range = document.createRange();
        range.selectNodeContents(cost);
        return headers.length === 6 && headers[5] === 'To' && cost.textContent === '42.5000'
            && range.getClientRects().length === 1 && table.parentElement.scrollWidth <= table.parentElement.clientWidth + 1;
    })()`), 'receiving table fits at 820px with the full unit cost and populated destination');
    await viewport(390,844);
    checked(await evaluate(`(() => {
        const wrap = document.querySelector('#record-dialog article .table-wrap');
        const label = wrap.querySelector('tbody td:last-child .cell-label');
        return label.innerText === 'To' && label.getBoundingClientRect().width > 0 && wrap.scrollWidth <= wrap.clientWidth + 1;
    })()`), 'receiving detail shows labeled values within the mobile dialog');
    await viewport(1366,900);
    await clickRecord('a[href*="edit=1"]');
    await recordReady('[data-lines-form]');
    checked(await evaluate('document.querySelector("[data-lines-form]").elements["lines[0][quantity]"].value==="6.000"'),'draft edit modal restores the saved line quantity');
    await evaluate('const editForm=document.querySelector("[data-lines-form]");editForm.elements["lines[0][quantity]"].value="7.500";editForm.querySelector("button[value=edit]").click();true');
    await confirmOperation();
    await recordReady('article.panel');
    checked(await evaluate('document.querySelector("#record-dialog").dataset.url')===receiptDetail,'draft edit retains the original document');
    await clickRecord('button[value=post]');
    await confirmOperation();
    await until(()=>evaluate('document.querySelector("#record-dialog article.panel")?.innerText.includes("POSTED")'),'Receipt posting did not complete');
    checked(await evaluate('document.querySelector("#record-dialog").dataset.url')===receiptDetail,'same receipt reached posted status in the modal');
    await clickRecord('button[value=print]');
    await recordReady('.dialog-paper-tools');
    checked(await evaluate('document.querySelector("#record-dialog").dataset.paper==="landscape" && document.querySelector(".dialog-paper-tools").nextElementSibling.shadowRoot.querySelector(".ruled").textContent.includes("7.5")'),'posted receipt opens as a landscape paper preview inside the record modal');
    await clickRecord('a[href*="format=prepare"]');
    await recordReady('input[name^=fields]');
    await evaluate('const fields=document.querySelector("#record-dialog form");fields.elements["fields[Invoice No.]"].value="MODAL-INVOICE";fields.requestSubmit();true');
    await recordReady('.dialog-paper-tools');
    checked(await evaluate('document.querySelector(".dialog-paper-tools").nextElementSibling.shadowRoot.textContent.includes("MODAL-INVOICE")'),'paper-only edits return to the completed modal preview');
    const modalPdf=await evaluate('fetch(document.querySelector(".dialog-paper-tools a[href*=\'format=pdf\']").href).then(r=>r.headers.get("content-type"))');
    checked(modalPdf==='application/pdf','completed modal offers the corresponding PDF');
    await navigate('modules/stock-balance/index.php');
    const materialBalances = await evaluate(`Array.from(document.querySelectorAll('.balance-by-material tbody tr'),
        row => Array.from(row.cells, cell => cell.innerText.trim()))`);
    const wire = materialBalances.find(row => row[0] === code);
    checked(wire?.slice(3,6).join(',') === '107.500,3.125,110.625',
        'stock balance combines posted quantities across warehouses and conditions');
    checked(!materialBalances.some(row => row[0] === importCode),
        'stock balance excludes materials with zero on hand');
    checked(materialBalances.some(row => row[1] === 'Test meter' && row.slice(3,6).join(',') === '0.000,1.000,1.000'),
        'materials with only damaged stock still appear');
    const unitTotals = await evaluate(`Array.from(document.querySelectorAll('.balance-by-unit tbody tr'),
        row => Array.from(row.cells, cell => cell.innerText.trim()))`);
    checked(unitTotals.some(row => row[0] === username.slice(8) && row[3] === '110.625')
        && unitTotals.some(row => row[0] === 'PC' && row[3] === '1.000'), 'stock balance totals are grouped by unit');
    await navigate('modules/stock-balance/index.php?q=Imported+test+material');
    checked(await evaluate('!!document.querySelector(".balance-by-material .empty-state") && document.querySelector(".pagination-bar small").textContent.includes("0 records") && !document.querySelector(".balance-by-unit")'),
        'searching for a zero-stock material returns no balances or unit totals');
    await navigate('modules/stock-balance/index.php?q='+encodeURIComponent(code));
    checked(await evaluate("document.querySelectorAll('.balance-by-material tbody tr').length === 1 && document.querySelectorAll('.balance-by-unit tbody tr').length === 1"),
        'material search filters both the balance list and unit totals');
    await evaluate('document.querySelector(".balance-by-material a[data-open-dialog]").click(); true');
    await recordReady('table');
    checked(await evaluate('document.querySelector("#record-dialog").innerText.includes("DAMAGED")'),
        'material details show the warehouse and condition breakdown');
    await navigate('modules/materials/index.php?id='+ids.material);
    checked(await evaluate('document.querySelector("main").innerText.includes("107.500")'),'posted quantity updates the displayed warehouse balance');
    await navigate('modules/materials/index.php?edit=1');
    checked(await evaluate('document.querySelector("main").innerText.includes("Bin card details") && document.querySelector("main").innerText.includes("Stock No.")'),'material entry uses the bin card fields');
    await navigate('modules/materials/bin-card.php?format=print&id='+ids.material+'&warehouse_id='+ids.warehouse);
    checked(await evaluate('document.querySelector(".ruled").innerText.includes("Receipts") && document.querySelector(".ruled").innerText.includes("107.500")'),'printed bin card shows the posted running balance');
    await navigate('modules/reports/forms.php');
    checked(await evaluate('document.querySelectorAll(\'select[name="template"] option[value]:not([value=""])\').length === 8'),'all eight blank paper forms are available');
    await evaluate('const f=document.querySelector("main form");f.elements.template.value="credit";f.querySelector("button[value=print]").click();true');
    await until(()=>evaluate('document.querySelector(".paper-sheet h1")?.textContent==="Material Credit Ticket"'),'blank form selection did not open');
    checked(await evaluate('!!document.querySelector(".write-row") && !document.querySelector(".document-status")'),'blank credit ticket has writing rows and no transaction status');
    const receiptPaper='modules/reports/document.php?type=RECEIPT&template=receiving&id='+ids.receipt;
    await navigate(receiptPaper+'&format=prepare');
    await evaluate('const p=document.querySelector("main form");p.elements["fields[Invoice No.]"].value="QA-PRINT-19";p.querySelector("input[name$=\'[delivered]\']").value="105";p.requestSubmit();true');
    await until(()=>evaluate('document.querySelector(".paper-sheet")?.innerText.includes("QA-PRINT-19")'),'supplementary paper fields did not reach the print preview');
    checked(await evaluate('document.querySelector(".ruled tbody tr").innerText.includes("105") && document.querySelector(".ruled tbody tr").innerText.includes("100")'),'receipt preview retains separate delivery and accepted amounts');
    const pdfResponse=await evaluate('fetch(document.querySelector(".paper-tools a:last-child").href).then(async r=>[r.status,r.headers.get("content-type"),new TextDecoder().decode((await r.arrayBuffer()).slice(0,5))])');
    checked(pdfResponse[0]===200 && pdfResponse[1]==='application/pdf' && pdfResponse[2]==='%PDF-','annotated paper preview downloads as a PDF');
    await navigate('modules/reports/index.php?report=inventory-summary&format=print');
    checked(await evaluate('!!document.querySelector(".letterhead img") && document.querySelector(".paper-sheet").innerText.includes("Insulated wire")'),'filtered report uses CELCO letterhead and actual material rows');
    await navigate('modules/reports/index.php');
    await evaluate('document.querySelector("main a[href$=\'workbooks.php\']").click()');
    await until(()=>evaluate('document.querySelector("main")?.innerText.includes("No monthly workbooks have been loaded")'),'Reports did not open the empty workbook library');
    await fs.mkdir(path.join(site,'cli'));
    const loader = path.join(site,'cli/load-monthly-workbooks.php');
    await fs.copyFile(path.join(root,'cli/load-monthly-workbooks.php'),loader);
    const loaded = spawnSync(php,[loader,path.join(temp,'warehouse.xlsx'),path.join(temp,'office.xlsx')],{encoding:'utf8',windowsHide:true});
    if (loaded.status !== 0) throw new Error('Monthly workbook load failed. '+loaded.stderr);
    await navigate('modules/reports/workbooks.php');
    checked(await evaluate('document.querySelector("main").innerText.includes("1,234.56")'),'workbook recap displays the saved closing amount');
    await navigate('modules/reports/workbooks.php?view=meters&q=QA-001');
    checked(await evaluate('document.querySelector("main tbody").innerText.includes("QA-001")'),'meter register finds a serial by its source value');
    await navigate('modules/reports/workbooks.php?view=materials&q=Workbook');
    checked(await evaluate('document.querySelector("main tbody").innerText.includes("30.86")'),'material search formats closing amounts');
    await evaluate('document.querySelector("main tbody a").click();true');
    await recordReady('a[href*="source_book"]');
    checked(await evaluate('document.querySelector("#record-dialog").innerText.includes("30.864")'),'row detail preserves the full saved amount');
    const workbookPdf = await evaluate('fetch(document.querySelector("#record-dialog a[href*=\'format=pdf\']").href).then(async r=>new TextDecoder().decode((await r.arrayBuffer()).slice(0,5)))');
    checked(workbookPdf==='%PDF-','workbook row downloads as a PDF');
    await clickRecord('a[href*="source_book"]');
    await recordReady('input[name=reorder_level]');
    checked(await evaluate('document.querySelector("#record-dialog input[name=name]").value==="Workbook test item" && document.querySelector("#record-dialog input[name=reorder_level]").value==="5"'),'adding a catalog material copies the selected row’s name and reorder level');
    await viewport(320,640);
    await navigate('modules/reports/workbooks.php?view=materials');
    checked(await evaluate(`(() => {
        const wrap = document.querySelector('main .table-wrap');
        const action = wrap.querySelector('tbody .row-actions a').getBoundingClientRect();
        return wrap.scrollWidth <= wrap.clientWidth + 1 && action.left >= 0 && action.right <= innerWidth && action.height >= 44;
    })()`), '320px workbook report fits each row and its Open action');
    await navigate(receiptPaper + '&format=print');
    checked(await evaluate(`(() => {
        const area = document.querySelector('.paper-table-scroll');
        area.scrollLeft = area.scrollWidth;
        return document.querySelector('.paper-sheet').getBoundingClientRect().right <= innerWidth
            && area.scrollLeft > 0 && area.querySelector('th:last-child').getBoundingClientRect().right <= innerWidth;
    })()`), '320px receiving preview fits the phone and its last column can be reached');
    await navigate('modules/serials/index.php?id='+ids.serial);
    checked(await evaluate(`(() => {
        const area = document.querySelector('.dt-layout-table > div');
        const head = area.querySelector('th:last-child');
        area.scrollLeft = area.scrollWidth;
        head.click();
        return area.scrollLeft > 0 && head.getBoundingClientRect().right <= innerWidth
            && document.querySelector('.dt-search input').getBoundingClientRect().right <= innerWidth;
    })()`), '320px serial history scrolls inside its table with search and sorting available');
    const modules=(await fs.readdir(path.join(site,'modules'),{withFileTypes:true}))
        .filter(v=>v.isDirectory() && !['roles','audit-logs'].includes(v.name)).map(v=>v.name);
    const variants={
        materials:['?edit=1','?id='+ids.material,'?id='+ids.material+'&edit=1'],
        categories:['?edit=1','?id='+ids.category],warehouses:['?id='+ids.warehouse],departments:['?id='+ids.department],
        'stock-in':['?type=RECEIPT&new=1','?type=RECEIPT&id='+ids.receipt],
        'stock-out':['?new=1'],returns:['?new=1'],transfers:['?new=1'],adjustments:['?new=1'],disposals:['?new=1'],
        'stock-transactions':['?type=RECEIPT','?type=RECEIPT&new=1','?type=RECEIPT&id='+ids.receipt,'?type=ADJUSTMENT&new=1'],
        requisitions:['?new=1','?id='+ids.request],'stock-counts':['?id='+ids.count,'?id='+ids.count+'&print=1'],
        serials:['?id='+ids.serial],
        users:['?new=1','?id='+ids.actor],
    };
    const routes=modules.flatMap(name=>['',...(variants[name]||[])].map(part=>'modules/'+name+'/index.php'+part));
    for (const width of [320,390,768,1366]) {
        await viewport(width,width===390?844:900);
        let good=0;
        for (const route of routes) {
            const result=await navigate(route);
            if (!result.workspace || responses.get(base+route)!==200 || result.content>width+1) {
                checked(false,width+'px '+route+' ('+result.heading+', '+result.content+'px, HTTP '+responses.get(base+route)+')');
            } else good++;
        }
        checked(good===routes.length,width+'px '+good+'/'+routes.length+' module list, form and detail pages');
    }
    checked([...responses].some(([url,status])=>url.endsWith('/api/notifications.php') && status===200),'notification bell Fetch returns 200');
    for (const issue of new Set(issues)) checked(false,issue);
    if (failures.length) throw new Error(failures.length+' browser checks failed');
} finally {
    if (browserControl) await browserControl.send('Browser.close').catch(()=>{});
    if (client) client.close();
    if (browserControl) browserControl.close();
    for (const child of children.reverse()) {
        if (child.exitCode===null) child.kill();
    }
    const resolved=await fs.realpath(temp);
    if (path.dirname(resolved)===tempRoot && path.basename(resolved).startsWith('celco-browser-')) {
        await fs.rm(resolved,{recursive:true,force:true,maxRetries:12,retryDelay:180});
    }
}
