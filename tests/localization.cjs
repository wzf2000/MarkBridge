const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const parse = require('prettier/plugins/babel').parsers.babel.parse;
const { window: w, close } = require('./helpers/wp-runtime.cjs')();
const fullCatalogRaw = fs.readFileSync('plugin/languages/markbridge-zh_CN-mbb-i18n.json', 'utf8');
const frontendCatalogRaw = fs.readFileSync(
  'plugin/languages/markbridge-zh_CN-mbb-i18n-frontend.json',
  'utf8',
);
const catalog = JSON.parse(fullCatalogRaw).locale_data.messages;
const frontendCatalog = JSON.parse(frontendCatalogRaw).locale_data.messages;
const manifest = JSON.parse(fs.readFileSync('plugin/languages/catalog-manifest.json', 'utf8'));
const labels = JSON.parse(fs.readFileSync('plugin/languages/messages.json', 'utf8'));
const plurals = JSON.parse(fs.readFileSync('plugin/languages/plurals.json', 'utf8'));
try {
  w.eval(fs.readFileSync('plugin/i18n.js', 'utf8'));
  w.wp.i18n.resetLocaleData({}, 'markbridge');
  assert.equal(w.MBBI18n.t('Close'), 'Close');
  for (const count of [0, 1, 2])
    assert.equal(
      w.MBBI18n.n('one difference', 'many differences', count),
      count === 1 ? 'one difference' : 'many differences',
    );
  w.wp.i18n.setLocaleData(catalog, 'markbridge');
  assert.equal(w.MBBI18n.t('Close'), '关闭');
  for (const [english, chinese] of Object.entries(labels))
    assert.equal(w.MBBI18n.safe(english, chinese), true, english);
  const single = '%1$s difference: green additions, red deletions, and gray unchanged context.',
    plural = '%1$s differences: green additions, red deletions, and gray unchanged context.';
  for (const count of [0, 1, 2])
    assert.equal(
      w.MBBI18n.format(w.MBBI18n.n(single, plural, count), count),
      `共 ${count} 处差异；绿色为新增，红色为删除，灰色为未变上下文。`,
    );
  for (const invalid of ['<img onerror=x>', '关闭 %q', '\0关闭']) {
    w.wp.i18n.setLocaleData({ Close: [invalid] }, 'markbridge');
    assert.equal(w.MBBI18n.t('Close'), 'Close');
  }
  assert.equal(w.MBBI18n.safe('Value %1$s', '值 %1$s %q'), false);
  assert.equal(w.MBBI18n.safe('100% complete', '100% 完成'), true);
  for (const [source, translated, expected] of JSON.parse(
    fs.readFileSync('tests/fixtures/localization-shapes.json', 'utf8'),
  )) {
    assert.equal(w.MBBI18n.safe(source, translated), expected, source);
    w.wp.i18n.setLocaleData({ [source]: [translated] }, 'markbridge');
    assert.equal(w.MBBI18n.t(source), expected ? translated : source, source);
  }
  w.wp.i18n.setLocaleData(catalog, 'markbridge');
  let failure;
  try {
    w.MBB.toBlocks('$$\nx\n');
  } catch (error) {
    failure = error;
  }
  assert.equal(failure.code, 'UNCLOSED_MATH');
  assert.equal(failure.message, 'The block formula lacks paired $$ delimiters');
  assert.equal(w.MBBI18n.error(failure), labels[failure.message]);
  assert.match(w.MBB.formatLocation(failure.location), /第 1 行/);
  const source =
    '---\r\nmarkbridge: 1\r\ntitle: "作者标题"\r\n---\r\n\r\n:::mbb:v1 code-tabs {"id":"versions","defaultTab":"one","tabs":[{"id":"one","title":"","terminalNewline":false}]}\r\n```\r\na\r\nb\r\n```\r\n:::mbb:end\r\n\r\n正文 $x$。\r\n';
  const zh = w.MBB.importDocument(source, 'LOCALE');
  assert.match(zh.serialized, /代码/); // Immutable legacy fallback caption, not locale-dependent UI.
  w.wp.i18n.resetLocaleData({}, 'markbridge');
  const en = w.MBB.importDocument(source, 'LOCALE');
  assert.equal(en.source, zh.source);
  assert.equal(en.serialized, zh.serialized);
  assert.equal(
    w.MBB.importPairedDocument(zh.source, zh.serialized, 'LOCALE').serialized,
    zh.serialized,
  );
  w.wp.i18n.setLocaleData(catalog, 'markbridge');
  assert.equal(w.MBB.importPairedDocument(en.source, en.serialized, 'LOCALE').source, source);
  const snapshot = JSON.stringify(
    JSON.parse(fs.readFileSync('tests/fixtures/block-adapters.json')).descriptors,
  );
  w.MBB.configureBlockAdapters(snapshot);
  const registryBefore = JSON.stringify(w.MBB.adapterDescriptors());
  w.wp.i18n.resetLocaleData({}, 'markbridge');
  assert.equal(JSON.stringify(w.MBB.adapterDescriptors()), registryBefore);
  // Frontend-only localization catalog: deterministic, strictly smaller, complete for all public JS.
  assert.equal(
    manifest.files['markbridge-zh_CN-mbb-i18n-frontend.json'],
    crypto.createHash('sha256').update(frontendCatalogRaw).digest('hex'),
  );
  assert.ok(
    Buffer.byteLength(frontendCatalogRaw) < 30_000 &&
      Buffer.byteLength(frontendCatalogRaw) * 10 < Buffer.byteLength(fullCatalogRaw),
    'Frontend catalog must stay compact relative to the full catalog',
  );
  const allCatalogKeys = new Set([
    ...Object.keys(labels),
    ...plurals.flatMap((entry) => [entry.single, entry.plural]),
  ]);
  const frontendSources = [
    'plugin/presentation-loader.js',
    'plugin/math.js',
    'plugin/mathml.js',
    'plugin/math-explorer.js',
    'plugin/media-presentation.js',
    'plugin/components.js',
    'plugin/component-resources.js',
    'plugin/relation-map.js',
    'plugin/relation-map-v2.js',
    'plugin/relation-map-v3.js',
    'plugin/relation-map-layout-v3.js',
    'plugin/relation-map-v3-reader.js',
    'plugin/knowledge-map.js',
    'plugin/teaching.js',
    'plugin/diagnostics.js',
    'plugin/references-ui.js',
  ];
  const expectedFrontendKeys = new Set();
  for (const file of frontendSources) {
    const ast = parse(fs.readFileSync(file, 'utf8'));
    (function walk(node) {
      if (!node || typeof node !== 'object') return;
      if (node.type === 'StringLiteral' && allCatalogKeys.has(node.value))
        expectedFrontendKeys.add(node.value);
      if (node.type === 'TemplateLiteral' && node.expressions.length === 0) {
        const value = node.quasis[0]?.value?.cooked;
        if (allCatalogKeys.has(value)) expectedFrontendKeys.add(value);
      }
      for (const [key, value] of Object.entries(node)) {
        if (['loc', 'comments', 'tokens'].includes(key)) continue;
        if (Array.isArray(value)) value.forEach(walk);
        else if (value && typeof value === 'object') walk(value);
      }
    })(ast);
  }
  const actualFrontendKeys = new Set(Object.keys(frontendCatalog).filter((key) => key !== ''));
  assert.deepEqual([...actualFrontendKeys].sort(), [...expectedFrontendKeys].sort());
  for (const key of actualFrontendKeys) {
    assert.deepEqual(frontendCatalog[key], catalog[key], key);
    assert.equal(w.MBBI18n.safe(key, frontendCatalog[key][0]), true, key);
  }
  w.wp.i18n.resetLocaleData({}, 'markbridge');
  w.wp.i18n.setLocaleData(frontendCatalog, 'markbridge');
  for (const key of [
    'Copy',
    'Copied',
    'Formula reader',
    'Whole formula',
    'Open the original image',
    'Technical details',
    'Connections to other branches',
    'Document references',
  ])
    assert.equal(w.MBBI18n.t(key), labels[key], key);
  assert.equal(
    'The block formula lacks paired $$ delimiters' in frontendCatalog,
    false,
    'Admin/converter-only strings must stay out of the frontend catalog',
  );
  console.log(
    'Localization English/Chinese/fallback/plurals, frontend split and exact persisted document contracts passed.',
  );
} finally {
  close();
}
