'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function fixture(fetch) {
  const window = {};
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/assets/js/care-forms.js'), 'utf8'), {
    window, fetch, AbortController, URL, location: { href: 'http://localhost/' }
  });
  return window;
}
const person = { id: 11, first_name: 'Ada', last_name: 'Student', kind: 'student', mis_id: 'S001' };
const response = results => ({ ok: true, json: async () => ({ results }) });

for (const component of ['referralForm', 'newCaseForm', 'appointmentRequest']) {
  test(`${component}: successful search, selection, change and minimum length`, async () => {
    let calls = 0;
    const state = fixture(async () => { calls++; return response([person]); })[component]({ patientUrl: '/api/patients/search' });
    state.searchTerm = 'A';
    await state.searchPatient();
    assert.equal(calls, 0);
    state.searchTerm = 'Ada';
    await state.searchPatient();
    assert.equal(state.results[0], person);
    assert.equal(state.searchComplete, true);
    assert.equal(state.searching, false);
    state.selectPerson(person);
    assert.equal(state.selectedPerson, person);
    assert.equal(state.results.length, 0);
    state.changePerson();
    assert.equal(state.selectedPerson, null);
    assert.equal(state.searchTerm, '');
  });
}

test('input invalidates pending work immediately, before the next debounced search', async () => {
  let resolve;
  const state = fixture(() => new Promise(done => { resolve = done; })).newCaseForm({ patientUrl: '/api/patients/search' });
  state.searchTerm = 'Ada';
  const pending = state.searchPatient();
  state.searchTerm = 'New';
  state.patientInput();
  resolve(response([person]));
  await pending;
  assert.equal(state.results.length, 0);
  assert.equal(state.searchComplete, false);
  assert.equal(state.searching, false);
});

test('late response cannot replace a newer successful result', async () => {
  const pending = [];
  const state = fixture(() => new Promise(done => pending.push(done))).referralForm({ patientUrl: '/api/patients/search' });
  state.searchTerm = 'Old';
  const old = state.searchPatient();
  state.searchTerm = 'Ada';
  const current = state.searchPatient();
  pending[1](response([person]));
  await current;
  pending[0](response([]));
  await old;
  assert.equal(state.results[0], person);
});

test('HTTP, network and malformed responses show a retryable error, not no matches', async () => {
  for (const fetch of [async () => ({ ok: false }), async () => { throw new TypeError('offline'); }, async () => response(null)]) {
    const state = fixture(fetch).newCaseForm({ patientUrl: '/api/patients/search' });
    state.searchTerm = 'Ada';
    await state.searchPatient();
    assert.match(state.searchError, /Please try again/);
    assert.equal(state.searchComplete, false);
    assert.equal(state.results.length, 0);
    assert.equal(state.searching, false);
  }
});

test('successful empty response is distinct from failure and destroy cancels pending work', async () => {
  const state = fixture(async () => response([])).newCaseForm({ patientUrl: '/api/patients/search' });
  state.searchTerm = 'Nobody';
  await state.searchPatient();
  assert.equal(state.searchComplete, true);
  assert.equal(state.searchError, '');
  let resolve;
  const pendingState = fixture(() => new Promise(done => { resolve = done; })).newCaseForm({ patientUrl: '/api/patients/search' });
  pendingState.searchTerm = 'Ada';
  const pending = pendingState.searchPatient();
  pendingState.destroy();
  resolve(response([person]));
  await pending;
  assert.equal(pendingState.results.length, 0);
});
