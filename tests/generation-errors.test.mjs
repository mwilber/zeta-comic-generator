import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = path => readFileSync(new URL('../' + path, import.meta.url), 'utf8');
const context = vm.createContext({ console: { log() {}, error() {} } });
vm.runInContext(source('scripts/modules/ComicGeneratorApi.js').replace(/^import .*;\r?\n/gm, '').replace(/^export /gm, '') +
    source('scripts/modules/ComicGenerationWorkflow.js').replace(/^export /gm, '') +
    '\nglobalThis.Api = ComicGeneratorApi; globalThis.Workflow = ComicGenerationWorkflow;', context);
const api = new context.Api({ onUpdate() {} });
for (const descriptions of [['one', 'two'], ['one', 'two', 'three', 'four'], ['one', '', 'three'], ['one', null, 'three'], { length: 3 }]) {
    api.comic = { panels: [{}, {}, {}] };
    api.fetchApi = async () => ({ json: { descriptions } });
    assert.ok((await api.WriteBackground()).error, 'Malformed descriptions accepted');
    assert.ok(api.comic.panels.every(panel => !panel.background), 'Invalid response partially applied');
}
api.fetchApi = async () => ({ json: { descriptions: ['one', 'two', 'three'] } });
assert.equal(await api.WriteBackground(), api.comic);
let imageRequests = 0;
api.fetchApi = async () => { imageRequests++; return { json: { url: 'https://example.com/image.png' } }; };
assert.equal(await api.DrawBackgrounds(), api.comic);
assert.equal(imageRequests, 3);
api.comic = { panels: [{ background: 'one' }, { background: 'two' }, {}] };
imageRequests = 0;
assert.ok((await api.DrawBackgrounds()).error);
assert.equal(imageRequests, 0, 'Incomplete descriptions wasted paid image requests');
assert.ok((await api.DrawBackground({}, {}, 2)).error, 'Missing description returned undefined');
api.comic.panels[2].background = 'three';
api.fetchApi = async () => ({ error: 'ratelimit' });
assert.equal((await api.DrawBackground({}, api.comic.panels[0], 0)).error, 'ratelimit');
api.DrawBackground = async () => undefined;
assert.ok((await api.DrawBackgrounds()).error, 'Undefined image result crashed');

const methods = ['WriteConcept', 'WriteScript', 'WriteBackground', 'DrawBackgrounds', 'DrawAction', 'WriteContinuity'];
for (const failing of [...methods, null]) {
    const statuses = [];
    const fake = { ClearComicData() {}, comic: {} };
    for (const name of methods) fake[name] = async () => {
        if (name === failing) throw new Error('Simulated exception');
        return {};
    };
    const result = await new context.Workflow({ api: fake, onStatus: status => statuses.push(status) }).Generate('test');
    assert.equal(result.error, failing ? 'generation' : undefined);
    assert.equal(statuses.at(-1), failing ? 'generation' : 'complete');
}

// Exercise the actual page handler and SetStatus with a minimal DOM. No browser,
// model calls, or live comics are needed to verify dialog and button cleanup.
const page = source('scripts/generate.js');
const generate = page.slice(page.indexOf('async function GenerateStrip()'), page.indexOf('\n}\n', page.indexOf('async function GenerateStrip()')) + 3);
const status = page.slice(page.indexOf('function SetStatus(status)'), page.indexOf('\n}\n', page.indexOf('function SetStatus(status)')) + 3);
for (const outcome of ['throw', 'error', 'ratelimit', 'success']) {
    const elements = Object.fromEntries(['query', 'generate', 'story-model', 'script-model', 'image-model', 'image-style', 'series-id', 'save', 'strip'].map(id => [id, {
        value: id === 'query' ? 'test premise' : '', style: {}, disabled: false,
        setAttribute() { this.disabled = true; }, removeAttribute() { this.disabled = false; }, focus() {},
    }]));
    let visible = false;
    const pageContext = vm.createContext({
        console: { error() {} }, alert() {}, api: {}, comicRenderer: { clear() {} }, ClearElements() {}, UpdateProgress() {},
        document: { body: { dataset: {} }, getElementById: id => elements[id] },
        progressDialog: { Show() { visible = true; }, Hide() { visible = false; }, Stage() {} },
        ComicGenerationWorkflow: class {
            async Generate() {
                if (outcome === 'throw') throw new Error('Unexpected workflow failure');
                return outcome === 'success' ? { comic: {} } : { error: outcome };
            }
        },
    });
    await vm.runInContext(status + generate + '\nGenerateStrip()', pageContext);
    assert.equal(visible, false, 'Progress dialog remained open: ' + outcome);
    assert.equal(elements.generate.disabled, false);
    assert.equal(elements.query.disabled, false);
    assert.equal(pageContext.document.body.dataset.status, outcome === 'success' ? 'complete' : outcome === 'ratelimit' ? 'ratelimit' : 'error');
    assert.equal(elements.query.value, outcome === 'success' ? '' : 'test premise');
}
console.log('Generation validation, exception handling and UI cleanup checks passed.');
