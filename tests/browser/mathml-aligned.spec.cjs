const { test, expect } = require('@playwright/test');
const fs = require('node:fs/promises');
const tex = String.raw`\begin{aligned}
f(x) &= x^2 + 2x + 1 \\
     &= (x+1)^2
\end{aligned}`;

test('authored two-line aligned retains equations, powers, TeX and row reading order', async ({
  page,
}, testInfo) => {
  await page.goto('/front');
  await page.waitForFunction(() => !!window.MBB_MATH?.presentationMathML);
  const result = await page.evaluate(async (tex) => {
    const converted = await MBB_MATH.presentationMathML(tex, true);
    if (!converted.mathml) return converted;
    const xml = new DOMParser().parseFromString(converted.mathml, 'application/xml');
    const engine = [...document.querySelectorAll('iframe')].find((frame) =>
      frame.src.includes('math-engine'),
    );
    const raw = await engine.contentWindow.MathJax.tex2mmlPromise(tex, { display: true });
    const probe = document.createElement('section');
    probe.id = 'aligned-mathml-probe';
    probe.style.cssText = 'padding:24px;background:white;color:black';
    probe.innerHTML = converted.mathml;
    const authored = document.createElement('pre');
    authored.className = 'wp-block-mbb-math';
    authored.append(document.createElement('code'));
    authored.firstChild.textContent = tex;
    const preview = document.createElement('div');
    preview.innerHTML = await MBB_MATH.preview(authored.outerHTML);
    const rawPreview = document.createElement('div');
    rawPreview.innerHTML = raw;
    const heading = (text) => {
      const node = document.createElement('h3');
      node.textContent = text;
      return node;
    };
    probe.prepend(heading('Validated MathML'));
    probe.append(
      heading('Published CHTML'),
      preview,
      heading('Original MathJax MathML'),
      rawPreview,
    );
    document.body.replaceChildren(probe);
    await document.fonts.ready;
    const rows = [...probe.querySelector('math').querySelectorAll('mtr')];
    const text = (node) => node.textContent.replace(/[\s\u2061\u2062]/g, '');
    const box = (node) => {
      const { x, y, width, height } = node.getBoundingClientRect();
      return { x, y, width, height };
    };
    return {
      reason: converted.reason,
      raw,
      mathml: converted.mathml,
      chtml: preview.innerHTML,
      tex: xml.querySelector('annotation').textContent,
      rows: [...xml.querySelectorAll('mtr')].map(text),
      equals: [...xml.querySelectorAll('mo')].filter((node) => node.textContent === '=').length,
      powers: [...xml.querySelectorAll('msup')].map((node) => node.lastElementChild.textContent),
      stripped: xml.querySelectorAll(
        '[data-break-align],[data-semantic-fencepointer],[data-semantic-id]',
      ).length,
      indents: [...xml.querySelectorAll('mstyle')].map((node) => node.getAttribute('indentshift')),
      boxes: rows.map(box),
      previewRows: [...preview.querySelectorAll('mjx-mtr')].map(box),
      previewPowers: preview.querySelectorAll('mjx-msup').length,
      previewEqualBoxes: [...preview.querySelectorAll('mjx-mo')]
        .filter((node) => node.textContent === '=')
        .map(box),
      rawEqualBoxes: [...rawPreview.querySelectorAll('mo')]
        .filter((node) => node.textContent === '=')
        .map(box),
      equalBoxes: [...probe.querySelector('math').querySelectorAll('mo')]
        .filter((node) => node.textContent === '=')
        .map(box),
    };
  }, tex);
  expect(result.reason).toBe(null);
  expect(result.tex).toBe(tex);
  expect(result.rows).toEqual(['f(x)=x2+2x+1', '=(x+1)2']);
  expect(result.equals).toBe(2);
  expect(result.powers).toEqual(['2', '2']);
  expect(result.stripped).toBe(0);
  expect(result.indents).toEqual(['2em', '2em']);
  expect(result.boxes).toHaveLength(2);
  expect(result.previewRows).toHaveLength(2);
  expect(result.previewRows[1].y).toBeGreaterThan(result.previewRows[0].y);
  expect(result.previewPowers).toBe(2);
  expect(result.boxes[1].y).toBeGreaterThan(result.boxes[0].y);
  expect(result.boxes.every((box) => box.width > 1 && box.height > 1)).toBe(true);
  expect(Math.abs(result.previewEqualBoxes[0].x - result.previewEqualBoxes[1].x)).toBeLessThan(2);
  // Chromium's native MathML layout is compared with the engine's unmodified output,
  // not mistaken for the CHTML renderer used by the published page and PDF.
  const nativeDelta = result.equalBoxes[0].x - result.equalBoxes[1].x;
  const rawDelta = result.rawEqualBoxes[0].x - result.rawEqualBoxes[1].x;
  expect(Math.abs(nativeDelta - rawDelta)).toBeLessThan(0.1);
  await fs.mkdir(testInfo.outputDir, { recursive: true });
  for (const [name, body] of Object.entries({
    'original.mathml': result.raw,
    'validated.mathml': result.mathml,
    'preview.html': result.chtml,
    'geometry.json': JSON.stringify(
      {
        tex,
        nativeDelta,
        rawDelta,
        rows: result.rows,
        powers: result.powers,
        equals: result.equals,
        native: result.equalBoxes,
        original: result.rawEqualBoxes,
        chtml: result.previewEqualBoxes,
      },
      null,
      2,
    ),
  }))
    await fs.writeFile(testInfo.outputPath(name), body);
  await testInfo.attach('aligned-geometry', {
    body: JSON.stringify({ nativeDelta, rawDelta, rows: result.rows }),
    contentType: 'application/json',
  });
  await page
    .locator('#aligned-mathml-probe')
    .screenshot({ path: testInfo.outputPath('aligned.png') });
});

test('aligned generated attributes retain their exact structural and finite bounds', async ({
  page,
}) => {
  await page.goto('/front');
  await page.waitForFunction(() => !!window.MarkBridgeMathML);
  const result = await page.evaluate(() => {
    const wrap = (body) => '<math xmlns="http://www.w3.org/1998/Math/MathML">' + body + '</math>';
    const pointer =
      '<msup data-semantic-type="superscript" data-semantic-role="leftright" data-semantic-fencepointer="31"><mrow><mo data-semantic-id="31" data-semantic-type="fence" data-semantic-role="close">)</mo></mrow><mn>2</mn></msup>';
    const rejected = [
      '<mtable columnalign="right left" data-break-align="top bottom"><mtr><mtd><mi>x</mi></mtd></mtr></mtable>',
      '<mi data-break-align="bottom top">x</mi>',
      '<mstyle indentshift="101em"><mi>x</mi></mstyle>',
      '<mstyle indentshift="url(https://example.invalid)"><mi>x</mi></mstyle>',
      '<mi indentshift="2em">x</mi>',
      pointer.replace('fencepointer="31"', 'fencepointer="32"'),
      pointer.replace('role="close"', 'role="open"'),
      pointer.replace('<mn>2</mn>', '<mn data-semantic-id="31">2</mn>'),
      pointer.replace('fencepointer="31"', 'fencepointer="javascript:bad()"'),
      '<mrow>' +
        pointer.replace('fencepointer="31"', 'fencepointer="32"') +
        '<mo data-semantic-id="32" data-semantic-type="fence" data-semantic-role="close">)</mo></mrow>',
    ].map((raw) => {
      try {
        MarkBridgeMathML.validate(wrap(raw), 'original');
        return 'accepted';
      } catch (error) {
        return error.mbbCode;
      }
    });
    let audit;
    try {
      MarkBridgeMathML.audit(
        new DOMParser().parseFromString(wrap(pointer), 'application/xml').documentElement,
      );
      audit = 'accepted';
    } catch (error) {
      audit = error.mbbCode;
    }
    return { rejected, audit };
  });
  expect(result.rejected).toEqual(Array(10).fill('MATHML_UNSUPPORTED'));
  expect(result.audit).toBe('MATHML_UNSUPPORTED');
});
