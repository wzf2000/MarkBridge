// Exercise the real installation/scanner in an isolated browser, without WordPress.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const playwright = require(process.env.PNET_PLAYWRIGHT_PATH || 'playwright');
const source = fs.readFileSync(path.join(__dirname, '../src/inline-math-editor.js'), 'utf8');
const scanner = source
  .slice(source.indexOf('const FORMAT ='), source.indexOf('function SmallPreview'))
  .replace(/export /g, '');
(async () => {
  const browser = await playwright[process.env.MARKBRIDGE_FRAME_BROWSER || 'chromium'].launch();
  try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/*', (route) =>
      route.fulfill({
        contentType: 'text/html',
        body: '<!doctype html><body><p contenteditable="true"><span class="mbb-math" data-mbb-tex="x">$x$</span></p></body>',
      }),
    );
    await page.goto('http://127.0.0.1:8765/frames');
    await page.evaluate(() => {
      window.readFrames = [];
      const descriptor = Object.getOwnPropertyDescriptor(
        HTMLIFrameElement.prototype,
        'contentDocument',
      );
      Object.defineProperty(HTMLIFrameElement.prototype, 'contentDocument', {
        ...descriptor,
        get() {
          readFrames.push(this.id);
          return descriptor.get.call(this);
        },
      });
      window.MBB_MATH = { render: async () => '<mjx-container>formula</mjx-container>' };
    });
    await page.addScriptTag({
      content:
        'const T = (s) => s, F = (s, value) => s.replace("%1$s", value);\n' +
        scanner +
        '\ninstallInlineMathDecorations();',
    });
    const add = async (id, attrs) => {
      await page.evaluate(
        async ({ id, attrs }) => {
          const frame = document.createElement('iframe');
          frame.id = id;
          for (const [key, value] of Object.entries(attrs)) frame.setAttribute(key, value);
          const loaded = new Promise((resolve) =>
            frame.addEventListener('load', resolve, { once: true }),
          );
          document.body.append(frame);
          await loaded;
        },
        { id, attrs },
      );
    };
    const formula =
      '<p contenteditable="true"><span class="mbb-math" data-mbb-tex="x">$x$</span></p>';
    await add('opaque', { sandbox: '', srcdoc: formula });
    await add('remote', { src: 'http://localhost:8765/remote' });
    await add('allowed', { sandbox: 'AlLoW-SaMe-OrIgIn', srcdoc: formula });
    await add('blank', { src: 'about:blank?editor#canvas' });
    await add('srcdoc', { srcdoc: formula });
    await page.evaluate(async () => {
      const child = document.getElementById('srcdoc').contentDocument.createElement('iframe');
      child.id = 'nested';
      child.src = '/nested-editor';
      const loaded = new Promise((resolve) =>
        child.addEventListener('load', resolve, { once: true }),
      );
      document.getElementById('srcdoc').contentDocument.body.append(child);
      await loaded;
    });
    await page.evaluate((formula) => {
      document.getElementById('blank').contentDocument.body.innerHTML = formula;
    }, formula);
    await page.waitForFunction(() =>
      ['allowed', 'blank', 'srcdoc'].every((id) =>
        document
          .getElementById(id)
          .contentDocument.querySelector('span')
          .shadowRoot?.querySelector('mjx-container'),
      ),
    );
    await page.waitForFunction(() =>
      document
        .getElementById('srcdoc')
        .contentDocument.getElementById('nested')
        .contentDocument.querySelector('span')
        .shadowRoot?.querySelector('mjx-container'),
    );
    // A previously readable frame can become an opaque preview on its next load.
    await page.evaluate(async (formula) => {
      const frame = document.getElementById('allowed');
      frame.id = 'changed-opaque';
      frame.setAttribute('sandbox', '');
      const loaded = new Promise((resolve) =>
        frame.addEventListener('load', resolve, { once: true }),
      );
      frame.srcdoc = formula + ' next';
      await loaded;
      document.body.append(document.createElement('hr'));
    }, formula);
    await page.waitForTimeout(100);
    const reads = await page.evaluate(() => readFrames);
    for (const denied of ['opaque', 'remote', 'changed-opaque'])
      assert(!reads.includes(denied), denied);
    assert(reads.includes('allowed') && reads.includes('blank'));
    assert.deepEqual(errors, []);
    console.log(
      'Inline math frame scan: same-origin/srcdoc/blank render; opaque/cross-origin/load transition skipped; no pageerrors',
    );
  } finally {
    await browser.close();
  }
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
