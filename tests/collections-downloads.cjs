// Real collection controls with normal registered publication formats and modeled HTTP responses.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require(path.join(process.env.MARKBRIDGE_TEST_RUNTIME, 'node_modules/jsdom'));
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
const messages = JSON.parse(fs.readFileSync('plugin/languages/messages.json', 'utf8'));
(async () => {
  for (const language of ['en', 'zh']) {
    for (const [adapter, extension, mime, label, historical, clientKind] of [
      ['pdf-print', 'pdf', 'application/pdf', 'Download PDF'],
      ['pdf-archive', 'pdf', 'application/pdf', 'Download PDF'],
      ['server-epub', 'epub', 'application/epub+zip', 'Download EPUB'],
      ['server-html', 'html', 'text/html', 'Download HTML'],
      ['server-zip', 'zip', 'application/zip', 'Download ZIP'],
      ['snapshot-v1', 'zip', 'application/zip', 'Download snapshot ZIP', true],
      ['legacy-epub', 'epub', 'application/epub+zip', 'Download EPUB', true],
      ['publisher-web', 'zip', 'application/zip', 'Download web book ZIP', false, 'legacy'],
      ['publisher-epub', 'epub', 'application/epub+zip', 'Download EPUB', false, 'output'],
    ]) {
      const dom = new JSDOM('<div id="mbb-collections"></div>', {
        url: 'http://collections.invalid/',
        runScripts: 'outside-only',
      });
      const w = dom.window;
      try {
        const T = (text) => (language === 'zh' ? messages[text] || text : text);
        w.MBBI18n = { t: T };
        w.MBB_COLLECTIONS = { url: '/wp-json/mbb/v1/collections', nonce: 'synthetic-model-only' };
        const collection = 'B_' + '2'.repeat(32);
        const token = '3'.repeat(64);
        const requests = [];
        const bytes = Buffer.from('Normal synthetic ' + extension + ' publication');
        const client = clientKind ? { version: '1.0.0', fingerprint: '5'.repeat(64) } : null;
        w.Blob = Blob;
        Object.defineProperty(w.crypto, 'subtle', {
          value: require('node:crypto').webcrypto.subtle,
        });
        let downloaded;
        w.URL.createObjectURL = (blob) => {
          assert.equal(blob.size, bytes.length);
          return 'blob:synthetic-publication';
        };
        w.URL.revokeObjectURL = () => {};
        w.HTMLAnchorElement.prototype.click = function () {
          downloaded = this.download;
        };
        w.fetch = async (url, options) => {
          const suffix = new URL(url).pathname.replace('/wp-json/mbb/v1/collections', '');
          requests.push({ suffix, method: options.method });
          let data;
          if (suffix === '')
            data = {
              items: [{ id: collection, title: 'Historical collection', chapters: 1 }],
              revision: 'catalog',
              adapters: {
                'snapshot-v1': { title: 'Snapshot ZIP' },
                [adapter]: { title: adapter, extension, mime, client },
              },
            };
          else if (suffix === '/' + collection)
            data = {
              collection_id: collection,
              revision: 'saved',
              chapterSummaries: [],
              config: {
                schema: 1,
                title: 'Historical collection',
                lang: 'en-US',
                rights: '',
                cover: null,
                privateOptIn: false,
                chapters: [{ key: 'C_' + '1'.repeat(32), post_id: 1 }],
              },
            };
          else if (suffix === '/prepare')
            data = {
              token,
              receipt: 'receipt',
              scope: [],
              resourceCount: 0,
              resourceBytes: 0,
              client,
              adapter,
              snapshot_sha256: 'snapshot',
              ...(!historical ? { artifact: { extension, mime, bytes: bytes.length } } : {}),
            };
          else if (suffix.endsWith('/confirm')) data = { confirmed: true };
          else if (suffix.endsWith('/inputs'))
            return { ok: true, blob: async () => new w.Blob([bytes]) };
          else if (suffix.endsWith('/client-download'))
            data = { ...JSON.parse(options.body), authorized: true };
          else if (suffix.endsWith('/download'))
            return { ok: true, blob: async () => new w.Blob([bytes], { type: mime }) };
          else throw Error('Unexpected publication request: ' + suffix);
          return { ok: true, json: async () => data };
        };
        w.eval(fs.readFileSync('plugin/collections-ui.js', 'utf8'));
        await tick();
        if (clientKind)
          assert(
            w.MarkBridgeCollections.registerClient(adapter, {
              schema: 1,
              ...client,
              label: adapter,
              build: async () => ({
                blob: new w.Blob([bytes]),
                previewHTML: '<p>Normal publication</p>',
              }),
              ...(clientKind === 'output'
                ? {
                    output: {
                      filename: 'markbridge-book.epub',
                      downloadLabel: T('Download EPUB'),
                      generateLabel: 'Generate EPUB',
                      previewLabel: 'EPUB preview',
                      description: 'Client EPUB description',
                    },
                  }
                : {}),
            }),
          );
        const select = (name) => w.document.querySelector(`select[aria-label="${T(name)}"]`);
        const button = (name) =>
          [...w.document.querySelectorAll('button')].find((b) => b.textContent === T(name));
        const change = (node, value) => {
          node.value = value;
          node.dispatchEvent(new w.Event('change', { bubbles: true }));
        };
        change(select('Saved collections'), collection);
        await tick();
        change(select('Export format'), adapter);
        if (clientKind) {
          assert(
            w.document.body.textContent.includes(
              clientKind === 'output'
                ? 'Client EPUB description'
                : T(
                    'Generate a complete offline web book in your browser, inspect its static preview, then confirm and download. Articles and resources are checked again before download.',
                  ),
            ),
          );
        } else if (adapter !== 'snapshot-v1') {
          const description =
            'This publication is prepared on the server. Review the snapshot scope, then confirm and download the selected format. Articles and resources are checked again before download.';
          assert(
            w.document.body.textContent.includes(T(description)),
            adapter + ': accurate server preparation help',
          );
        } else
          assert(
            w.document.body.textContent.includes(
              T(
                'This ZIP is a fixed publication snapshot for an export adapter, not yet a complete reading website. Articles and resource bytes are checked again before confirmation and download.',
              ),
            ),
          );
        button('Prepare snapshot').click();
        await tick();
        assert(button(label), adapter + ': format-specific download label');
        assert.equal(button(label).disabled, true);
        if (clientKind) {
          button(clientKind === 'output' ? 'Generate EPUB' : 'Generate web book').click();
          for (let attempt = 0; attempt < 20 && !w.document.querySelector('iframe'); attempt++)
            await tick();
          const preview = w.document.querySelector('iframe');
          assert(preview, 'Client publication must build its preview');
          preview.onload();
        }
        button('Confirm this snapshot').click();
        await tick();
        assert.equal(button(label).disabled, false);
        button(label).click();
        await tick();
        assert.equal(
          downloaded,
          clientKind
            ? clientKind === 'output'
              ? 'markbridge-book.epub'
              : 'markbridge-webbook.zip'
            : 'markbridge-collection.' + extension,
        );
        assert(
          requests.some(
            (r) =>
              r.suffix === '/jobs/' + token + (clientKind ? '/client-download' : '/download') &&
              r.method === 'POST',
          ),
        );
        assert.equal(w.document.querySelector('[role="status"]').textContent, '');
      } finally {
        w.close();
      }
    }
  }
  console.log(
    'PDF, archival PDF, EPUB, HTML, ZIP, and historical downloads passed in English and Chinese.',
  );
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
