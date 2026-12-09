// Compare the public editor SDK and standalone extension browser fixtures with the same calls.
'use strict';
const path = require('node:path');
const fs = require('node:fs');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const mainRoot = path.resolve(__dirname, '../..');
const source = '\ufeff# 合成文章\r\n\r\n中文😀原文 \t\r\n';

function setupCore(text) {
  const state = {
    source: text,
    holdCapture: false,
    imports: [],
    applied: [],
    invalidate: () => core.invalidate(),
  };
  const core = MBBCreateDocumentTools({
    stamp: () => 'fixed',
    canReadPreview: () => true,
    context: () => ({}),
    styles: () => '',
    diff: (target, before, after) => {
      target.textContent = after;
    },
    apply: (doc) => state.applied.push(doc.source),
    api: async (route, payload) => {
      if (route !== 'document-tools/capture')
        return {
          before: text,
          html: '<p>Example</p>',
          document: { source: payload.source, serialized: 'proposed' },
        };
      if (state.holdCapture)
        await new Promise((resolve) => {
          state.releaseCapture = resolve;
        });
      return {
        source: text,
        serialized: '<!-- paired fixture -->\r\n' + text,
        documentId: 'fixture-document',
        identity: { namespace: 'test', document: 'test' },
        sourceSha256: 's',
        serializedSha256: 'b',
        receipt: 'internal receipt',
      };
    },
  });
  window.MBB_MATH = { preview: async (html) => html };
  window.MBBSourceTools = { frameDocument: () => '<p>Example</p>' };
  window.MarkBridgeBatch = {
    open: (files) => {
      state.imports.push(files);
    },
  };
  window.ToolFixture = state;
  const menu = document.createElement('div');
  document.body.append(menu);
  core.menu(menu);
}

async function exercise({ text, real }) {
  const sdk = window.MarkBridgeDocumentTools,
    state = window.ToolFixture,
    names = [];
  const check = (value, name) => {
    if (!value) throw Error(name);
    names.push(name);
  };
  const rejected = async (f) => {
    try {
      await f();
      return false;
    } catch {
      return true;
    }
  };
  const tool = { label: 'Conformance', render() {} };
  const open = async () => {
    document.querySelector(real ? '.mbb-document-tools button' : '[data-tool="probe"]').click();
    await new Promise((r) => setTimeout(r, 0));
  };
  const close = () =>
    document.querySelector(real ? 'dialog[open] button' : '#fixture-close').click();
  sdk.registerTool('probe', tool);
  check(await rejected(() => sdk.registerTool('probe', tool)), 'duplicate registration rejected');
  check(await rejected(() => sdk.capture()), 'capture requires an open tool');
  await open();
  const first = await sdk.capture();
  check(
    first.source === text && first.serialized === '<!-- paired fixture -->\r\n' + text,
    'exact paired bytes',
  );
  check(
    Object.isFrozen(first) && Object.isFrozen(first.identity) && !('receipt' in first),
    'immutable public snapshot',
  );
  const second = await sdk.capture();
  check(
    !sdk.isCurrent(first.openingToken) && sdk.isCurrent(second.openingToken),
    'new capture replaces old token',
  );
  state.invalidate();
  check(!sdk.isCurrent(second.openingToken), 'editor change expires token');
  const files = [new File([text], 'example.md')];
  await sdk.importFiles(files);
  check(state.imports.length === 1, 'real File forwarded');
  for (const [name, invalid] of [
    ['no files', []],
    ['not a File', [{}]],
    ['eleven files', Array(11).fill(files[0])],
  ]) {
    check(await rejected(() => sdk.importFiles(invalid)), name + ' rejected');
  }
  const opening = await sdk.capture();
  const staleApply = sdk.propose({ openingToken: opening.openingToken, source: 'Revision' });
  const apply = real ? 'dialog[open] .button-primary' : '#fixture-apply';
  const wait = async (selector) => {
    for (let i = 0; i < 50; i++) {
      const found = document.querySelector(selector);
      if (found) return found;
      await new Promise((r) => setTimeout(r, 20));
    }
    throw Error('Candidate control missing: ' + selector);
  };
  const applyButton = await wait(apply);
  state.invalidate();
  applyButton.click();
  check(
    (await rejected(() => staleApply)) && state.applied.length === 0,
    'changing the document before Apply prevents replacement',
  );
  const candidate = applyButton.closest('dialog');
  const dismissed = new Promise((resolve) =>
    candidate.addEventListener('close', resolve, { once: true }),
  );
  candidate.close();
  await dismissed;
  // Finish the second request before releasing the first. It must retain its own token.
  state.holdCapture = true;
  const old = sdk.capture();
  if (!state.releaseCapture) throw Error('capture did not reach its pending request');
  state.holdCapture = false;
  const current = await sdk.capture();
  state.releaseCapture();
  check(
    (await rejected(() => old)) && sdk.isCurrent(current.openingToken),
    'superseded capture rejects without expiring winner',
  );
  state.releaseCapture = null;
  state.holdCapture = true;
  const closing = sdk.capture();
  if (!state.releaseCapture) throw Error('capture did not reach its pending request');
  const closed = new Promise((resolve) =>
    document.querySelector('dialog[open]').addEventListener('close', resolve, { once: true }),
  );
  close();
  await closed;
  state.releaseCapture();
  check(await rejected(() => closing), 'capture finishing after close rejects');
  return names;
}

async function main() {
  const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
  try {
    const extensionRoots = process.argv.slice(2).map((dir) => path.resolve(dir));
    for (const repo of [mainRoot, ...extensionRoots]) {
      const real = repo === mainRoot;
      const page = await browser.newPage({ serviceWorkers: 'block' });
      const html = real
        ? '<!doctype html><body></body>'
        : fs
            .readFileSync(path.join(repo, 'tests/fixture.html'), 'utf8')
            .replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, '');
      await page.route('**/*', (r) =>
        r.request().isNavigationRequest()
          ? r.fulfill({ contentType: 'text/html', body: html })
          : r.abort(),
      );
      await page.goto('http://127.0.0.1/');
      await page.addScriptTag({
        path: path.join(repo, real ? 'plugin/document-tools.js' : 'tests/fixture-sdk.js'),
      });
      if (real) await page.evaluate(setupCore, source);
      else await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
      const pkg = require(path.join(repo, 'package.json')).name;
      try {
        const checks = await page.evaluate(exercise, { text: source, real });
        console.log(pkg + ': ' + checks.length + ' document-tools contract checks passed');
      } catch (error) {
        console.error(pkg + ': ' + error.message);
        process.exitCode = 1;
      }
      await page.close();
    }
  } finally {
    await browser.close();
  }
}
main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
