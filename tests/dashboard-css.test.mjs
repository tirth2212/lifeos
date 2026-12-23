import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const css = readFileSync(new URL('../public_html/assets/dashboard.css', import.meta.url), 'utf8');
const rule = (selector) => css.split('\n').find((line) => line.startsWith(`${selector}{`)) ?? '';

test('score labels wrap instead of being cut off', () => {
  const label = rule('.score-part small');

  assert.ok(label, 'label rule exists');
  assert.doesNotMatch(label, /white-space:nowrap|text-overflow:ellipsis/);
});

test('score values stay aligned when one label wraps', () => {
  assert.match(rule('.score-part'), /flex-direction:column/);
  assert.match(rule('.score-part strong'), /margin:auto /);
});

test('score parts go two by two when the card is narrow', () => {
  assert.match(rule('.dash-score'), /container-type:inline-size/);
  assert.match(css, /@container[^{]*max-width[^{]*\{\s*\.score-parts\{grid-template-columns:repeat\(2,/);
});
