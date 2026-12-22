import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const base = new URL(process.env.LIFEOS_TEST_URL || 'http://127.0.0.1:39181');
assert(base.host.startsWith('127.0.0.1:'), 'Use a loopback-only disposable test server.');
const owner = 'migration-fixture';
const secret = 'fixture-password-only';
const bearer = 'Bearer fixture-only-token-at-least-thirty-two-bytes';
let checks = 0;
const accounts = { owner: new Map(), other: new Map(), parallel: new Map(), partner: new Map() };

async function request(path, { session, method = 'GET', body, csrf, token, want = 200, json = true, space } = {}) {
    const headers = {};
    if (space !== undefined) headers['X-Space'] = space;
    if (json) headers.Accept = 'application/json';
    if (csrf) headers['X-CSRF-Token'] = csrf;
    if (token) headers.Authorization = token;
    const jar = accounts[session];
    if (jar?.size) headers.Cookie = [...jar.entries()].map(([key, val]) => key + '=' + val).join('; ');
    if (body !== undefined && !(body instanceof FormData) && !(body instanceof URLSearchParams)) {
        headers['Content-Type'] = 'application/json';
        body = JSON.stringify(body);
    }
    const response = await fetch(new URL(path, base), { method, headers, body, redirect: 'manual' });
    if (jar) for (const cookie of response.headers.getSetCookie()) {
        const [part] = cookie.split(';');
        const i = part.indexOf('=');
        jar.set(part.slice(0, i), part.slice(i + 1));
    }
    const text = await response.text();
    assert.equal(response.status, want, method + ' ' + path + ' → ' + text.slice(0, 250));
    checks++;
    return { response, text, data: response.headers.get('content-type')?.includes('application/json') ? JSON.parse(text) : null };
}

async function login(session, username, password, redirect = '/') {
    const page = await request('/login.php', { session, json: false });
    assert(page.response.headers.get('content-security-policy')?.includes("frame-ancestors 'self'"));
    const token = page.text.match(/name="_token" value="([^"]+)"/)?.[1];
    assert(token && token.length > 12);
    const auth = await request('/login.php', { session, method: 'POST', json: false, want: 302,
        body: new URLSearchParams({ username, password, redirect, _token: token }) });
    assert.equal(new URL(auth.response.headers.get('location'), base).origin, base.origin);
    return (await request('/state.php', { session })).data;
}

for (const path of ['state.php','users.php','credentials.php','habittify/api.php','kanban.php','finance-obligations.php','notepad-history.php','mail.php','weather.php','attachments.php','time-logs.php','household.php']) {
    await request('/' + path, { want: 401 });
}
await request('/api/v1/health', { want: 401 });
await request('/api/v1/health', { token: 'Bearer invalid', want: 401 });
assert.deepEqual((await request('/api/v1/health', { token: bearer })).data, { data: { ok: true, version: 1 } });
await request('/api/v1/health', { token: bearer, method: 'POST', want: 405 });
await request('/login.php', { method:'POST', json:false, want:403, body:new URLSearchParams({username:owner,password:secret}) });
assert.equal((await request('/logout.php', {want:405})).response.headers.get('allow'), 'POST');

const first = await login('owner', owner, secret, '//example.invalid');
assert.equal(first.user_id, 1);
assert.equal(first.default_timezone, 'America/New_York');
const auth = { session: 'owner', csrf:first.csrf };
await request('/', { ...auth, json:false });
for (const module of 'calendar finance goals growth habittify kanban notepad notes settings todo'.split(' ')) {
    for (const suffix of ['', '/', '/index.html']) {
        const {response} = await request('/' + module + suffix, {...auth, json:false, want:302});
        assert.equal(new URL(response.headers.get('location'), base).hash, '#/' + module);
    }
}
const bookmark = await request('/kanban/index.html?boardId=12&cardId=34', {...auth, json:false, want:302});
assert.equal(new URL(bookmark.response.headers.get('location'), base).hash, '#/kanban?boardId=12&cardId=34');
for (const removed of ['config.php', 'server.php', 'auth.php', 'api_auth.php', 'api.php']) {
    await request('/' + removed, { ...auth, want:404 });
}
await request('/assets/i18n/fa.json', auth);
await request('/assets/dates.js', {...auth, json:false});
if (process.env.LIFEOS_TEST_VUE_ASSETS === '1') {
    const loginPage = await request('/login.php', {json:false});
    assert.match(loginPage.text, /src="\/assets\/vue\/login\.mjs"/);
    const loginBundle = await request('/assets/vue/login.mjs', {json:false});
    assert.match(loginBundle.response.headers.get('content-type'), /^(?:application|text)\/javascript(?:;|$)/i);
    assert.equal(loginBundle.response.headers.get('set-cookie'), null);
    assert.equal(loginBundle.text, readFileSync(new URL('../../public_html/assets/vue/login.mjs', import.meta.url), 'utf8'));
    await request('/assets/vue-spa/entry.js', {want:401});

    const chunks = readdirSync(new URL('../../public_html/assets/vue-spa/chunks/', import.meta.url))
        .filter(name => /\.(?:js|css)$/.test(name))
        .map(name => 'assets/vue-spa/chunks/' + name);
    assert.ok(chunks.length >= 2, 'missing split SPA assets');
    for (const asset of ['assets/vue/assistant-chat-pilot.mjs',
        'assets/workspace-boot.mjs', 'assets/vue-spa/entry.js', ...chunks]) {
        const bundle = await request('/' + asset + '?v=1', {...auth, json:false});
        assert.match(bundle.response.headers.get('content-type'), asset.endsWith('.css') ? /^text\/css(?:;|$)/i : /^(?:application|text)\/javascript(?:;|$)/i);
        assert.equal(bundle.text, readFileSync(new URL('../../public_html/' + asset, import.meta.url), 'utf8'));
    }
}
const dashboard = async () => (await request('/api/v1/dashboard', {token:bearer})).data.data;
const workspaceDay = timezone => new Intl.DateTimeFormat('en-CA', {timeZone:timezone, year:'numeric', month:'2-digit', day:'2-digit'}).format(new Date());
assert.deepEqual((( { timezone, calendar, today }) => ({ timezone, calendar, today }))(await dashboard()), {
    timezone:'America/New_York', calendar:'gregorian', today:workspaceDay('America/New_York')
});
const saveDate = (key, value, revision = null, want = 200) =>
    request('/state.php', {...auth, method:'PUT', body:{key,value,revision}, want});
await saveDate('edi_timezone_v1', '+03:30', null, 422);
await saveDate('edi_calendar_v1', 'invalid', null, 422);
await saveDate('edi_timezone_v1', 'Pacific/Kiritimati');
await saveDate('edi_calendar_v1', 'jalali');
const changedDates = await dashboard();
assert.equal(changedDates.timezone, 'Pacific/Kiritimati');
assert.equal(changedDates.calendar, 'jalali');
assert.equal(changedDates.today, workspaceDay('Pacific/Kiritimati'));
const anotherSession = await login('parallel', owner, secret);
assert.equal(anotherSession.default_timezone, 'America/New_York');
assert.equal(anotherSession.data.edi_timezone_v1, 'Pacific/Kiritimati');
assert.equal(anotherSession.data.edi_calendar_v1, 'jalali');
await request('/state.php', {session:'parallel', csrf:anotherSession.csrf, method:'PUT', want:422,
    body:{key:'edi_timezone_v1', value:'invalid', revision:anotherSession.revisions.edi_timezone_v1}});
await request('/state.php', {session:'parallel', csrf:anotherSession.csrf, method:'PUT',
    body:{key:'edi_timezone_v1', value:'system', revision:anotherSession.revisions.edi_timezone_v1}});
assert.equal((await dashboard()).timezone, 'America/New_York');
await request('/habittify/api.php?route=habits', auth);
await request('/mail.php?view=settings', auth);
await request('/notepad-history.php', auth);
await request('/finance-obligations.php', auth);
await request('/credentials.php', auth);
assert.equal((await request('/kanban.php', {...auth, want:405})).response.headers.get('allow'), 'POST');
await request('/mail.php', {session:'owner', method:'POST', want:403, body:{action:'disconnect'}});
await request('/weather.php', {...auth, method:'POST', want:405});
await request('/storage/private/config.php', {...auth, want:404});

const value = JSON.stringify({notes: [
    {id:'private-demo', title:'private-only', body:'hidden', secret:true, updated:1},
    {id:'public-demo', title:'public-demo', body:'body', secret:false, updated:2},
], connections:[]});
await request('/state.php', { session:'owner', method:'PUT', want:403, body:{ key:'edi_notes_v1', value, revision:null } });
const rev = first.revisions.edi_notes_v1 ?? null;
await request('/state.php', { ...auth, method:'PUT', body:{ key:'edi_notes_v1', value, revision:rev } });
await request('/state.php', { ...auth, method:'PUT', want:409, body:{ key:'edi_notes_v1', value:'{}', revision:rev } });
const notes = await request('/api/v1/notes', { token: bearer });
assert.deepEqual(notes.data.data.map(x=>x.id), ['public-demo']);
await request('/api/v1/notes?include_secret=1', { token: bearer, want:403 });

const username = 'second-migration-fixture';
const password = 'another-fixture-only-password';
const created = await request('/users.php', { ...auth, method:'POST', want:201,
    body:{action:'create',username,password,confirm_password:password,current_password:secret} });
const second = await login('other', username, password);

const chatPath = '/assistant-chat.php/';
const chat = (action, body, options = {}) => request(chatPath + action, {...auth, method:'POST', body, ...options});
await request(chatPath+'message', {method:'POST',body:{message:'Show my tasks'},want:401});
await chat('message',{message:'Show my tasks'},{csrf:null,want:403});
await chat('message',{message:'Show my tasks'},{want:403});
const configureChat = options => request('/finance-analysis.php',{...options,method:'POST',
    body:{action:'save',key:'fixture',model:'test/chat',baseUrl:'https://example.org/v1'}});
await configureChat(auth);
await configureChat({session:'other',csrf:second.csrf});
const originalTodos = (await request('/state.php',auth)).data;
const todoProposal = (await chat('message',{message:'ثبت تسک: تماس با علی'})).data.proposal;
assert.equal(todoProposal.key,'edi_todos_v1');
assert.match(todoProposal.label,/تماس با علی/);
assert.equal((await request('/state.php',auth)).data.data.edi_todos_v1,originalTodos.data.edi_todos_v1);
await chat('apply',{id:todoProposal.id,revision:null},{session:'other',csrf:second.csrf,want:409});
const todo = (await chat('apply',{id:todoProposal.id,revision:originalTodos.revisions.edi_todos_v1 ?? null})).data.changed;
assert.equal(JSON.parse(todo.value).tasks.at(-1).title,'تماس با علی');
await chat('apply',{id:todoProposal.id,revision:todo.revision},{want:409});
assert.match((await chat('message',{message:'Show my tasks'})).data.reply,/تماس با علی/);
const cancelled = (await chat('message',{message:'Add task: Never create me'})).data.proposal;
await chat('cancel',{id:cancelled.id});
await chat('apply',{id:cancelled.id,revision:todo.revision},{want:409});
const stale = (await chat('message',{message:'Add task: Stale'})).data.proposal;
await request('/state.php',{...auth,method:'PUT',body:{key:todo.key,revision:todo.revision,
    value:JSON.stringify({...JSON.parse(todo.value),sort:'created'})}});
await chat('apply',{id:stale.id,revision:todo.revision},{want:409});
const chatGoal = (await request('/api/v1/goals',{token:bearer,method:'POST',want:201,
    body:{title:'مطالعهٔ آزمایشی',progressSource:'measure',measures:[{metric:'صفحات',target:50,current:0}]}})).data.data;
const goalsBefore = (await request('/state.php',auth)).data;
const goalProposal = (await chat('message',{message:'پیشرفت هدف مطالعهٔ آزمایشی رو به ۳۰ درصد برسون'})).data.proposal;
assert.equal(goalProposal.key,'edi_goals_v1');
const goalResult = (await chat('apply',{id:goalProposal.id,revision:goalsBefore.revisions.edi_goals_v1})).data.changed;
assert.equal(JSON.parse(goalResult.value).goals.find(goal=>goal.id===chatGoal.id).measures[0].current,15);
assert.match((await chat('message',{message:'Show my goals'})).data.reply,/مطالعهٔ آزمایشی — 30%/);
assert.equal((await chat('message',{message:'Delete every goal'})).data.proposal,undefined);
assert.notEqual(second.user_id, first.user_id);
await request('/finance-analysis.php',{...auth,method:'POST',body:{action:'clear'}});
await chat('message',{message:'Show my goals'},{want:403});
assert.equal(second.data.edi_notes_v1, undefined);
assert.equal(second.data.edi_timezone_v1, undefined);
assert.equal(second.data.edi_calendar_v1, undefined);
await request('/api/v1/notes', {session:'other', want:401});

// Exercise date validation, account isolation and transaction rollback through Laravel, not a second PHP router.
const habits = '/habittify/api.php?route=';
const logsPath = (start, end) => habits + 'logs' + (start === undefined ? '' : '&start=' + encodeURIComponent(start))
    + (end === undefined ? '' : '&end=' + encodeURIComponent(end));
for (const value of ['', '2028-2-01', '2028-02-30', '2027-02-29', '2028-13-01', '2028-00-01', '2028-02-00',
    '2028-02-29T00:00:00Z', ' 2028-02-29', '123', undefined]) {
    assert.ok((await request(logsPath(value, '2028-03-01'), {...auth, want:400})).data.error);
    assert.ok((await request(logsPath('2028-02-28', value), {...auth, want:400})).data.error);
}
await request(habits + 'logs&start[]=2028-02-29&end=2028-03-01', {...auth, want:400});
await request(logsPath('2028-03-01','2028-02-29'), {...auth, want:400});
const category = (await request(habits + 'categories', {...auth, method:'POST', want:201,
    body:{name:'Laravel cutover fixture'}})).data.category;
const ownerHabit = (await request(habits + 'habits', {...auth, method:'POST', want:201,
    body:{name:'Owner fixture habit',category:category.name}})).data.habit;
assert.equal(ownerHabit.category, category.name);
const otherAuth = {session:'other', csrf:second.csrf};
const otherHabit = (await request(habits + 'habits', {...otherAuth, method:'POST', want:201,
    body:{name:'Other fixture habit'}})).data.habit;
for (const date of ['2028-02-28','2028-02-29','2028-03-01','2028-03-02']) {
    await request(habits + 'logs/toggle', {...auth, method:'POST',
        body:{habit_id:ownerHabit.id, date, done:date !== '2028-03-02'}});
}
await request(habits + 'logs/toggle', {...otherAuth, method:'POST',
    body:{habit_id:otherHabit.id, date:'2028-02-29',done:true}});
assert.deepEqual((await request(logsPath('2028-02-29','2028-02-29'),auth)).data.logs,
    {'2028-02-29':[Number(ownerHabit.id)]});
assert.deepEqual(Object.keys((await request(logsPath('2028-02-28','2028-03-02'),auth)).data.logs),
    ['2028-02-28','2028-02-29','2028-03-01']);
const rollbackFixture = fileURLToPath(new URL('./habit-rollback-fixture.php', import.meta.url));
execFileSync('php', [rollbackFixture, 'arm']);
try {
    const failed = await request(habits+'categories/'+category.id, {...auth, method:'DELETE', want:503});
    assert.ok(failed.data.error);
    assert.doesNotMatch(failed.text, /intentional test rollback/i);
    assert.ok((await request(habits+'categories',auth)).data.categories.some(x=>x.id === category.id));
    assert.equal((await request(habits+'habits',auth)).data.habits.find(x=>x.id === ownerHabit.id).category, category.name);
} finally {
    execFileSync('php', [rollbackFixture, 'disarm']);
}
await request(habits+'categories/'+category.id, {...auth, method:'DELETE'});
assert.equal((await request(habits+'habits',auth)).data.habits.find(x=>x.id === ownerHabit.id).category, '');

const board = 'fixture-board', card = 'fixture-card';
const boardValue = JSON.stringify({boards:[{ id:board, columns:[{id:'one',cards:[{id:card}]}]}]});
await request('/state.php', { ...auth, method:'PUT', body:{key:'kanban_boards_v1',value:boardValue,revision:first.revisions.kanban_boards_v1 ?? null} });
const form = new FormData();
form.set('board', board);
form.set('card', card);
form.set('file', new Blob(['attachment fixture']), 'example.txt');
const upload = await request('/attachments.php', {...auth, method:'POST', body:form, want:201});
const id = upload.data.attachment.id;
// Timer history uses its own authenticated endpoint and survives a new session.
const logPath = '/time-logs.php';
assert.equal((await request(logPath, auth)).data.active, null);
await request(logPath+'/start', {session:'owner', method:'POST', body:{}, want:403});
const parallelAuth = {session:'parallel', csrf:anotherSession.csrf};
const attemptStart = ({session, csrf}) => fetch(new URL(logPath+'/start', base), {
    method:'POST', headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-Token':csrf,
        Cookie:[...accounts[session]].map(([key,val])=>key+'='+val).join('; ')}, body:'{}'
});
const races = await Promise.all([attemptStart(auth),attemptStart(parallelAuth)]);
assert.deepEqual(races.map(response=>response.status).sort(),[200,409]);
const started = await races.find(response=>response.ok).json();
assert.equal(started.active.title, '');
assert.equal(started.active.category, null);
assert.match(started.active.started_at, /^\d{4}-\d{2}-\d{2}T/);
const initialTimer = started.active.id;
assert.equal((await request(logPath, parallelAuth)).data.active.id, initialTimer);
assert.equal((await request(logPath, {session:'other'})).data.active, null);
await request(logPath+'/'+initialTimer, {session:'other', csrf:second.csrf, method:'PATCH', body:{title:'not yours'}, want:404});
assert(!Object.hasOwn((await request('/state.php', auth)).data.data,'edi_time_logs_v1'));
const named = await request(logPath+'/'+initialTimer, {...auth, method:'PATCH', body:{title:'Planning',category:'work'}});
assert.equal(named.data.active.title,'Planning');
await request(logPath+'/'+initialTimer, {...auth, method:'PATCH', body:{category:'invalid'}, want:422});
const switched = await request(logPath+'/switch', {...auth, method:'POST',
    body:{id:initialTimer,title:'Family',category:'relationships'}});
assert.notEqual(switched.data.active.id, initialTimer);
assert.equal(switched.data.entries.find(row=>row.id===initialTimer).ended_at, switched.data.active.started_at);
await request(logPath+'/stop', {...auth, method:'POST', body:{id:initialTimer}, want:409});
const stopped = await request(logPath+'/stop', {...auth, method:'POST', body:{id:switched.data.active.id}});
assert.equal(stopped.data.active,null);
assert.equal(stopped.data.entries.length,2);
await request(logPath+'/'+initialTimer, {...auth, method:'PATCH', body:{ended_at:null}, want:422});
const old = new Date(Date.now() - 10*86400000);
const oldEnd = new Date(old.getTime()+3600000);
const corrected = await request(logPath+'/'+initialTimer, {...auth, method:'PATCH',
    body:{started_at:old.toISOString(),ended_at:oldEnd.toISOString()}});
assert(!corrected.data.entries.some(row=>row.id===initialTimer));
assert.equal(corrected.data.timezone,'America/New_York');
const deletePath = logPath+'/'+switched.data.active.id;
await request(deletePath, {session:'owner', method:'DELETE', want:403});
await request(deletePath, {session:'other', csrf:second.csrf, method:'DELETE', want:404});
const running = (await request(logPath+'/start', {...auth, method:'POST', body:{}})).data.active;
const remaining = (await request(deletePath, {...auth, method:'DELETE'})).data;
assert.equal(remaining.active.id, running.id);
assert.equal(remaining.entries.length, 0);
await request(deletePath, {...auth, method:'DELETE', want:404});
await request(logPath+'/'+running.id, {...auth, method:'DELETE'});
assert.equal((await request(logPath, auth)).data.active, null);

// Phase 0 route walk: every browser endpoint, called as the second account while the owner still has data in
// all of them, must not echo anything the owner stored. JSON is re-serialised so escaped Unicode still matches.
const ownerMarkers = ['private-demo', 'public-demo', 'Owner fixture habit', 'Laravel cutover fixture',
    'تماس با علی', 'مطالعهٔ آزمایشی', 'attachment fixture'];
const walkedRoutes = [['/state.php', 200], [habits + 'categories', 200], [habits + 'habits', 200],
    [habits + 'logs&start=2028-01-01&end=2028-12-31', 200], ['/mail.php?view=settings', 200], ['/notepad-history.php', 200],
    ['/finance-obligations.php', 200], ['/time-logs.php', 200], ['/credentials.php', 200], ['/attachments.php?id=' + id, 404]];
for (const [path, want] of walkedRoutes) {
    const walked = await request(path, {session:'other', want});
    const body = walked.data ? JSON.stringify(walked.data) : walked.text;
    for (const marker of ownerMarkers) assert.ok(!body.includes(marker), path + ' leaked owner data: ' + marker);
}

// Phase 1 household: create, invite, join with a new account, the shared space, the deny list, and leaving.
assert.equal((await request('/household.php', auth)).data.household, null);
await request('/household.php', {session:'owner', method:'POST', body:{action:'create'}, want:403});
await request('/household.php', {...auth, method:'POST', body:{action:'nonsense'}, want:400});
await request('/household.php', {...auth, method:'POST', body:{action:'invite'}, want:403});
assert.equal((await request('/household.php', {...auth, method:'POST', body:{action:'create'}, want:201})).data.household.members.length, 1);
await request('/household.php', {...auth, method:'POST', body:{action:'create'}, want:409});
const invite = (await request('/household.php', {...auth, method:'POST', body:{action:'invite'}, want:201})).data.link;
assert.match(invite, /^\/join\/[0-9a-f]{64}$/);
await request('/join/' + '0'.repeat(64), {session:'partner', json:false, want:410});
const joinPage = await request(invite, {session:'partner', json:false});
assert.match(joinPage.text, /migration-fixture invited you/);
assert.equal(joinPage.response.headers.get('referrer-policy'), 'no-referrer');
const joinToken = joinPage.text.match(/name="_token" value="([^"]+)"/)?.[1];
const joinBody = (extra = {}) => new URLSearchParams({_token:joinToken, username:'partner-fixture',
    password:'partner-fixture-password', confirm_password:'partner-fixture-password', ...extra});
await request(invite, {session:'partner', method:'POST', json:false, want:403, body:new URLSearchParams({username:'x'})});
await request(invite, {session:'partner', method:'POST', json:false, want:422, body:joinBody({confirm_password:'a-different-password'})});
await request(invite, {session:'partner', method:'POST', json:false, want:409, body:joinBody({username})});
const joined = await request(invite, {session:'partner', method:'POST', json:false, want:303, body:joinBody()});
assert.equal(new URL(joined.response.headers.get('location'), base).pathname, '/');
const partnerState = (await request('/state.php', {session:'partner'})).data;
assert.notEqual(partnerState.user_id, first.user_id);
const partnerAuth = {session:'partner', csrf:partnerState.csrf};
await request(invite, {session:'partner', json:false, want:410});
assert.equal((await request('/household.php', partnerAuth)).data.household.members.length, 2);
await request('/users.php', {session:'partner', want:403});
assert((await request('/users.php', auth)).data.users.every(user => !user.username.startsWith('household-')));
const ours = {space:'ours'};
const sharedTodos = JSON.stringify({tasks:[{id:'shared-1', title:'ours task', due:'2026-01-05'}]});
await request('/state.php', {...auth, ...ours, method:'PUT', body:{key:'edi_todos_v1', value:sharedTodos, revision:null}});
assert.equal((await request('/state.php', {...partnerAuth, ...ours})).data.data.edi_todos_v1, sharedTodos);
assert.equal((await request('/state.php', partnerAuth)).data.data.edi_todos_v1, undefined);
assert.notEqual((await request('/state.php', auth)).data.data.edi_todos_v1, sharedTodos);
// Preferences follow the person into Ours; shared content stays shared.
await request('/state.php', {...auth, ...ours, method:'PUT', body:{key:'edi_language_v1', value:'fa', revision:null}});
assert.equal((await request('/state.php', auth)).data.data.edi_language_v1, 'fa');
const ownerInOurs = (await request('/state.php', {...auth, ...ours})).data;
assert.equal(ownerInOurs.data.edi_language_v1, 'fa');
assert.equal(ownerInOurs.data.edi_calendar_v1, 'jalali');
assert.equal(ownerInOurs.data.edi_todos_v1, sharedTodos);
assert.equal(ownerInOurs.user_id, 1, 'The state reply still names the person, not the household');
const partnerInOurs = (await request('/state.php', {...partnerAuth, ...ours})).data;
assert.equal(partnerInOurs.data.edi_language_v1, undefined);
assert.equal(partnerInOurs.revisions.edi_language_v1, undefined);
assert.equal(partnerInOurs.data.edi_calendar_v1, undefined);
assert.equal(partnerInOurs.data.edi_todos_v1, sharedTodos);
await request('/state.php', {...auth, ...ours, method:'PUT', body:{key:'legacy_backup_' + 'a'.repeat(32), value:'x', revision:null}, want:400});
// The joint ledger lives in Ours with its "paid by" tag; neither personal ledger sees it.
const jointLedger = JSON.stringify({Current:{incomes:[], expenses:[{id:'joint-1', categoryId:'food', amount:10, paidBy:'partner-fixture'}], categories:[{id:'food', label:'Food', target:100}]}});
const ledgerRevision = (await request('/state.php', {...auth, ...ours})).data.revisions.daramd_periods_v1 ?? null;
await request('/state.php', {...auth, ...ours, method:'PUT', body:{key:'daramd_periods_v1', value:jointLedger, revision:ledgerRevision}});
assert.equal((await request('/state.php', {...partnerAuth, ...ours})).data.data.daramd_periods_v1, jointLedger);
for (const who of [auth, partnerAuth]) assert(!String((await request('/state.php', who)).data.data.daramd_periods_v1 ?? '').includes('joint-1'));
for (const path of ['/mail.php?view=settings', '/credentials.php', '/users.php', '/household.php', '/finance-analysis.php','/time-logs.php', '/notepad-history.php', '/weather.php']) {
    await request(path, {...auth, ...ours, want:403});
}
for (const forged of ['5', 'OURS', 'household', 'ours;', 'ours,mine']) await request('/state.php', {...auth, space:forged, want:403});
await request('/state.php', {session:'other', csrf:second.csrf, ...ours, want:403});
// The Us view and what a person chooses to show there.
const act = (who, body, want = 200) => request('/household.php', {...who, method:'POST', body, want});
const shareKey = (await request('/household.php', auth)).data.household.share_key;
assert.match(shareKey, /^[0-9a-f]{32}$/);
await act(partnerAuth, {action:'score_sharing', enabled:'yes'}, 400);
await act(partnerAuth, {action:'share_habit', id:'1', shared:true}, 400);
await act(partnerAuth, {action:'share_habit', id:999999, shared:true}, 404);
await act(partnerAuth, {action:'score', score:101}, 400);
assert.equal((await act(partnerAuth, {action:'score_sharing', enabled:true})).data.household.share_score, true);
await act(partnerAuth, {action:'score', score:64});
const us = (await request('/household.php?view=us', auth)).data.us;
assert.equal(us.state, 'together');
assert.equal(us.partner, 'partner-fixture');
assert(us.list.some(item => item.title === 'ours task' && item.due === '2026-01-05'), 'The Ours calendar gets shared dates from here');
assert.equal(us.scores.find(item => item.username === 'partner-fixture').score, 64);
assert.equal((await request('/household.php?view=us', {session:'other'})).data.us.state, 'none');

// Copying into Ours: the original stays, the partner sees the copy.
const own = (await request('/state.php', auth)).data;
await request('/state.php', {...auth, method:'PUT', body:{key:'edi_notes_v1', value:JSON.stringify({notes:[{id:'copy-me', title:'Recipe', body:'soup', secret:false}], connections:[]}), revision:own.revisions.edi_notes_v1 ?? null}});
await act(auth, {action:'copy', type:'note', id:'copy-me'}, 201);
await act(auth, {action:'copy', type:'note', id:'copy-me'}, 409);
await act(auth, {action:'copy', type:'note', id:7}, 400);
await act(auth, {action:'copy', type:'mail', id:'copy-me'}, 400);
await act(partnerAuth, {action:'copy', type:'note', id:'copy-me'}, 404);
assert.match((await request('/state.php', {...partnerAuth, ...ours})).data.data.edi_notes_v1, /Recipe/);

const crowded = (await request('/household.php', {...auth, method:'POST', body:{action:'invite'}, want:201})).data.link;
const crowdedToken = (await request(crowded, {session:'other', json:false})).text.match(/name="_token" value="([^"]+)"/)?.[1];
await request(crowded, {session:'other', method:'POST', json:false, want:409, body:new URLSearchParams({_token:crowdedToken})});
// Each person's own API token: shown once, bound to them, and able to work in Ours only while they belong to it.
const partnerPassword = 'partner-fixture-password';
const tokenAct = (who, action, password, want = 200) => request('/api-token.php', {...who, method:'POST', want, body:{action, current_password:password}});
const mint = async (who, password) => 'Bearer ' + (await tokenAct(who, 'create', password, 201)).data.token;
assert.equal((await request('/api-token.php', partnerAuth)).data.token, null);
await request('/api-token.php', {session:'anonymous', want:401});
await request('/api-token.php', {...auth, ...ours, want:403});
await tokenAct(partnerAuth, 'create', 'not-the-password', 403);
await tokenAct({session:'partner'}, 'create', partnerPassword, 403);
await tokenAct(partnerAuth, 'publish', partnerPassword, 400);
const partnerBearer = await mint(partnerAuth, partnerPassword);
assert.equal(typeof (await request('/api-token.php', partnerAuth)).data.token.created_at, 'number');
assert.doesNotMatch((await request('/api/v1/notes', {token:partnerBearer})).text, /Recipe/, 'Mine is the token owner, not the first account');
assert.match((await request('/api/v1/notes', {token:partnerBearer, ...ours})).text, /Recipe/);
await request('/api/v1/goals', {token:partnerBearer, ...ours, method:'POST', want:201, body:{title:'token shared goal'}});
assert.match((await request('/state.php', {...auth, ...ours})).data.data.edi_goals_v1, /token shared goal/);
assert.doesNotMatch(String((await request('/state.php', partnerAuth)).data.data.edi_goals_v1 ?? ''), /token shared goal/);
for (const forged of ['5', 'household', 'OURS']) await request('/api/v1/health', {token:partnerBearer, space:forged, want:403});
await request('/api/v1/health', {token:'Bearer lifeos_' + '0'.repeat(64), want:401});
await request('/api/v1/health', {token:bearer, ...ours});
await request('/household.php', {...partnerAuth, ...ours, method:'POST', body:{action:'leave'}, want:403});
assert.equal((await request('/household.php', {...partnerAuth, method:'POST', body:{action:'leave'}})).data.household, null);
await request('/state.php', {...partnerAuth, ...ours, want:403});
// Leaving closes Ours to the token at once; its owner keeps their own space until they replace or revoke it.
await request('/api/v1/notes', {token:partnerBearer, ...ours, want:403});
await request('/api/v1/notes', {token:partnerBearer});
const replacedBearer = await mint(partnerAuth, partnerPassword);
await request('/api/v1/health', {token:partnerBearer, want:401});
await tokenAct(partnerAuth, 'revoke', partnerPassword);
await request('/api/v1/health', {token:replacedBearer, want:401});
assert.equal((await request('/state.php', {...auth, ...ours})).data.data.edi_todos_v1, sharedTodos);
await request('/household.php', {...partnerAuth, method:'POST', body:{action:'leave'}, want:409});
const alone = (await request('/household.php?view=us', auth)).data.us;
assert.equal(alone.state, 'solo');
assert.equal(alone.departed, 'partner-fixture');
assert.notEqual((await request('/household.php', auth)).data.household.share_key, shareKey);
await act(auth, {action:'dismiss_departed'});
assert.equal((await request('/household.php?view=us', auth)).data.us.departed, null);

const attachment = await request('/attachments.php?id='+id, {...auth, json:false});
assert.equal(attachment.text,'attachment fixture');
assert(attachment.response.headers.get('content-disposition')?.startsWith('attachment;'));
await request('/attachments.php?id='+id, {session:'other', want:404});
await request('/attachments.php?id='+id, {session:'other', csrf: second.csrf, method:'DELETE', want:404});
await request('/attachments.php?id='+id, {...auth, method:'DELETE'});
await request('/attachments.php?id='+id, {...auth, want:404});

await request('/users.php', {...auth, method:'POST',
    body:{action:'update',id:created.data.id,username,active:false,current_password:secret}});
await request('/state.php', {session:'other', want:401});
await request('/users.php', {...auth, method:'POST',
    body:{action:'update',id:created.data.id,username,active:true,current_password:secret}});
const otherAgain = await login('other', username, password);
const otherBearer = await mint({session:'other', csrf:otherAgain.csrf}, password);
await request('/api/v1/health', {token:otherBearer});
const replacement = 'replacement-test-password';
await request('/users.php', {...auth, method:'POST',
    body:{action:'update',id:created.data.id,username,password:replacement,confirm_password:replacement,current_password:secret}});
await request('/api/v1/health', {token:otherBearer, want:401});
await request('/state.php', {session:'other', want:401});
await request('/logout.php', {session:'owner', method:'POST', want:403});
const ownerBearer = await mint(auth, secret);
const updated = await request('/credentials.php', {...auth, method:'POST', body:{
    current_password:secret,new_username:owner+'-renamed',new_password:replacement,confirm_password:replacement,
}});
assert.notEqual(updated.data.csrf, auth.csrf);
await request('/api/v1/health', {token:ownerBearer, want:401});
await request('/logout.php', {...auth, method:'POST', want:403});
await request('/logout.php', {...auth, csrf:updated.data.csrf, method:'POST'});
await request('/state.php', {session:'owner', want:401});
await request('/state.php', {session:'parallel', want:401});
const renamedSession = await login('parallel', owner+'-renamed', replacement);
const htmlLogout = await request('/logout.php', {session:'parallel', csrf:renamedSession.csrf, method:'POST', json:false, want:303});
assert.equal(new URL(htmlLogout.response.headers.get('location'),base).pathname, '/login.php');
assert.match(htmlLogout.response.headers.get('cache-control'), /no-store/);
await request('/state.php', {session:'parallel', want:401});
const unauthorized = await request('/login.php', {session:'owner',json:false});
const loginToken = unauthorized.text.match(/name="_token" value="([^"]+)"/)?.[1];
for (let tries=0; tries<5; tries++) {
    await request('/login.php', {session:'owner',method:'POST',json:false,body:new URLSearchParams({_token:loginToken,username:owner,password:'wrong'})});
}
const locked = await request('/login.php', {session:'owner',method:'POST',json:false,want:429,
    body:new URLSearchParams({_token:loginToken,username:owner,password:'wrong'})});
assert(Number(locked.response.headers.get('retry-after')) > 0);
console.log('PASS: '+checks+' Laravel HTTP contract checks');


// Forwarded HTTPS is ignored from direct callers, and honoured only on a trusted proxy.
const forwarded = {'X-Forwarded-Proto':'https', 'X-Forwarded-For':'192.0.2.10', 'X-Forwarded-Host':'untrusted.invalid'};
const noProxy = await fetch(new URL('/login.php', base), {headers:forwarded, redirect:'manual'});
assert.equal(noProxy.status, 200);
assert.doesNotMatch(noProxy.headers.getSetCookie().join(';'), /; secure(?:;|$)/i);
const proxyBase = 'http://127.0.0.1:39183';
const trusted = await fetch(proxyBase+'/login.php', {headers:forwarded, redirect:'manual'});
assert.equal(trusted.status, 200);
assert.match(trusted.headers.getSetCookie().join(';'), /; secure(?:;|$)/i);
const locationCheck = await fetch(proxyBase+'/private-fixture', {headers:forwarded, redirect:'manual'});
assert.equal(locationCheck.status, 302);
const location = new URL(locationCheck.headers.get('location'), proxyBase);
assert.equal(location.hostname, '127.0.0.1');
assert.equal(location.protocol, 'https:');
console.log('PASS: trusted-proxy and secure-session cookie contract');
