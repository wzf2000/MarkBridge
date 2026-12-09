// Exercise the real collection UI with delayed HTTP responses; no authorization is modeled here.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require(path.join(process.env.MARKBRIDGE_TEST_RUNTIME, 'node_modules/jsdom'));
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
(async () => {
  const dom = new JSDOM('<div id="mbb-collections"></div>', {
    url: 'http://collections.invalid/',
    runScripts: 'outside-only',
  });
  const w = dom.window;
  try {
    w.MBB_COLLECTIONS = { url: '/wp-json/mbb/v1/collections', nonce: 'synthetic-model-only' };
    const config = {
      schema: 1,
      title: 'Saved collection',
      lang: 'en-US',
      rights: '',
      cover: null,
      privateOptIn: false,
      chapters: [{ key: 'C_' + '1'.repeat(32), post_id: 1 }],
    };
    const collection = 'B_' + '2'.repeat(32);
    const token = '3'.repeat(64);
    const requests = [];
    let releaseRead, releasePrepare;
    w.fetch = async (url, options) => {
      const suffix = new URL(url).pathname.replace('/wp-json/mbb/v1/collections', '');
      const request = {
        suffix,
        method: options.method,
        body: options.body && JSON.parse(options.body),
      };
      requests.push(request);
      let data;
      if (suffix === '' && options.method === 'GET')
        data = {
          items: [{ id: collection, title: config.title, chapters: 1 }],
          revision: 'catalog',
          adapters: {
            'snapshot-v1': { title: 'Snapshot ZIP' },
            'publisher-web': { title: 'Web book' },
          },
        };
      else if (suffix === '/' + collection)
        data = await new Promise((resolve) => (releaseRead = resolve));
      else if (suffix === '/prepare')
        data = await new Promise((resolve) => (releasePrepare = resolve));
      else if (options.method === 'DELETE') data = { cancelled: true };
      else throw Error('Unexpected UI request: ' + JSON.stringify(request));
      return { ok: true, json: async () => data };
    };
    w.eval(fs.readFileSync('plugin/collections-ui.js', 'utf8'));
    await tick();
    const select = (label) => w.document.querySelector(`select[aria-label="${label}"]`);
    const button = (label) =>
      [...w.document.querySelectorAll('button')].find((b) => b.textContent === label);
    const status = () => w.document.querySelector('[role="status"]').textContent;
    const change = (node, value) => {
      node.value = value;
      node.dispatchEvent(new w.Event('change', { bubbles: true }));
    };
    assert.equal(select('Export format').disabled, false);
    change(select('Saved collections'), collection);
    assert.equal(status(), 'Working…');
    assert.equal(
      select('Export format').disabled,
      true,
      'Format must not invalidate a pending saved-collection read',
    );
    // Even an already-queued change event must preserve that read's completion ticket.
    change(select('Export format'), 'publisher-web');
    releaseRead({ collection_id: collection, revision: 'saved', config, chapterSummaries: [] });
    await tick();
    assert.equal(status(), '');
    assert.equal(select('Saved collections').value, collection);
    assert.equal(select('Export format').value, 'snapshot-v1');
    assert.equal(select('Export format').disabled, false);
    assert.equal(button('Prepare snapshot').disabled, false);
    change(select('Export format'), 'publisher-web');
    assert.equal(
      select('Export format').value,
      'publisher-web',
      'Idle format selection remains usable',
    );
    button('Prepare snapshot').click();
    assert.equal(select('Export format').disabled, true);
    releasePrepare({ token, scope: [], resourceCount: 0, resourceBytes: 0, client: null });
    await tick();
    assert.equal(status(), '');
    assert(button('Cancel snapshot'));
    change(select('Export format'), 'snapshot-v1');
    await tick();
    assert(requests.some((r) => r.method === 'DELETE' && r.suffix === '/jobs/' + token));
    assert.equal(
      button('Cancel snapshot'),
      undefined,
      'Idle format change still discards the old snapshot',
    );
    assert.equal(button('Prepare snapshot').disabled, false);
    // Ordinary input changes still cancel work and clean up a late prepared snapshot.
    button('Prepare snapshot').click();
    const title = [...w.document.querySelectorAll('input')].find((n) => n.value === config.title);
    title.value = 'Changed while preparing';
    title.dispatchEvent(new w.Event('input', { bubbles: true }));
    const lateToken = '4'.repeat(64);
    releasePrepare({
      token: lateToken,
      scope: [],
      resourceCount: 0,
      resourceBytes: 0,
      client: null,
    });
    await tick();
    assert(requests.some((r) => r.method === 'DELETE' && r.suffix === '/jobs/' + lateToken));
    assert.equal(button('Cancel snapshot'), undefined);
    assert.equal(select('Export format').disabled, false);
    console.log(
      'Collection loading/format race, idle format changes, and late job cancellation passed.',
    );
  } finally {
    w.close();
  }
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
