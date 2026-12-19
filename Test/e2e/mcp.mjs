// The Locker tools against its page and the repair task. Started by mcp.sh.
import assert from 'node:assert/strict';
import {call, checkTools, denied, seed, web} from './mcp-client.mjs';

const project_id = seed.project;
const read = (as, action, args) => call(as, 'locker_read', action, {project_id, ...args});
const write = (as, action, args) => call(as, 'locker_write', action, {project_id, ...args});
const mixer = {name: 'Mixer & bowl', room: 'Kitchen', price: '100.00', warranty: '2028-05-19'};
await checkTools('locker', 'add', {project_id, ...mixer});

const {item} = await write('member', 'add', {...mixer, request_key: 'mixer'});
const item_id = item.id;
assert.deepEqual(item, {id: item_id, ...mixer, archived: false, revision: 1, repairs: []});
assert.deepEqual((await write('member', 'add', {...mixer, request_key: 'mixer'})).item, item);
assert.deepEqual((await read('reader', 'list', {query: 'bowl'})).items, [item]);
const moved = await write('member', 'update', {item_id, revision: 1, room: 'Garage'});
assert.deepEqual([moved.item.room, moved.item.price, moved.item.revision], ['Garage', '100.00', 2]);
assert.match((await write('member', 'update', {item_id, revision: 1, room: 'Loft'})).error, /changed since/);
const {item: {repairs: [repair]}} = await write('member', 'start_repair', {item_id, revision: 2});
assert.equal(repair.status, 'Open');
assert.match((await write('member', 'start_repair', {item_id, revision: 3})).error, /already open/);
console.log('PASS add once, list, update, refuse a stale change, start one repair');

const open = await web('member');
const page = await open({controller: 'LockerController', action: 'index', plugin: 'Locker', project_id, item_id});
assert.ok(page.includes(mixer.name) && page.includes('Garage') && page.includes('Moved from Kitchen to Garage'));
assert.ok((await open({controller: 'TaskViewController', action: 'show', project_id, task_id: repair.task_id})).includes('Repair ' + mixer.name));
const got = await read('reader', 'get', {item_id});
assert.deepEqual(got.items.map(({kind}) => kind), ['repair', 'edit', 'add']);
assert.match(got.items[0].happened, /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d-0[45]:00$/);
console.log('PASS the Locker page and the Kanboard task show the same');

const {revision} = got.item;
for (const action of ['archive', 'restore']) assert.deepEqual(await write('member', action, {item_id, revision}), denied, 'member ' + action);
for (const as of ['viewer', 'stranger', 'boss']) {
    assert.deepEqual(await write(as, 'add', mixer), denied, as + ' add');
    for (const action of ['update', 'start_repair', 'archive', 'restore']) assert.deepEqual(await write(as, action, {item_id, revision}), denied, as + ' ' + action);
}
assert.deepEqual((await read('viewer', 'get', {item_id})).item, got.item);
for (const as of ['stranger', 'boss']) {
    assert.deepEqual(await read(as, 'list'), denied);
    assert.deepEqual(await read(as, 'get', {item_id}), denied);
}
assert.deepEqual(await read('member', 'get', {item_id: 99999}), denied);
assert.match((await write('member', 'add', {...mixer, warranty: '2026-02-31'})).error, /^warranty: /);
console.log('PASS a viewer cannot write, a member cannot archive, a stranger and an app admin are denied');

const archived = await write('manager', 'archive', {item_id, revision});
assert.deepEqual([archived.item.archived, (await read('reader', 'list')).items.length], [true, 0]);
assert.equal((await write('manager', 'restore', {item_id, revision: archived.item.revision})).item.archived, false);
console.log('PASS a manager archives and restores');
