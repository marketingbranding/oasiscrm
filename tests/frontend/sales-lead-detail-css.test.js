import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

const manifest = JSON.parse(fs.readFileSync(new URL('../../public/build/manifest.json', import.meta.url), 'utf8'));
const cssPath = path.resolve('public/build', manifest['resources/css/app.css'].file);

function mediaDepthAt(source, index) {
    let depth = 0;
    const mediaPattern = /@media[^{}]*\{/g;
    let match;

    while ((match = mediaPattern.exec(source)) !== null && match.index < index) {
        let blockDepth = 1;
        let position = mediaPattern.lastIndex;

        while (blockDepth > 0 && position < source.length) {
            if (source[position] === '{') {
                blockDepth += 1;
            } else if (source[position] === '}') {
                blockDepth -= 1;
            }
            position += 1;
        }

        if (position > index) {
            depth += 1;
        }
    }

    return depth;
}

test('keeps desktop lead detail media query at top level in built CSS', () => {
    const css = fs.readFileSync(cssPath, 'utf8');
    const mediaQuery = '@media (width>=768px){.sales-lead-detail-mobile';
    const mediaIndex = css.indexOf(mediaQuery);

    assert.notEqual(mediaIndex, -1, `missing ${mediaQuery} in ${cssPath}`);
    assert.equal(mediaDepthAt(css, mediaIndex), 0, 'desktop media query is nested inside another media query');
    assert.match(css.slice(mediaIndex), /@media \(width>=768px\)\{\.sales-lead-detail-mobile\{display:none/);
});
