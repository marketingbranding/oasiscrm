import test from 'node:test';
import assert from 'node:assert/strict';
import { renderAnnouncementBody } from '../../resources/js/announcements.js';

test('wp238 announcement body escapes html and renders bold', () => {
    const html = renderAnnouncementBody("<script>alert('x')</script>\n**Tebal**");

    assert.doesNotMatch(html, /<script>/);
    assert.match(html, /&lt;script&gt;/);
    assert.match(html, /<strong>Tebal<\/strong>/);
});

test('wp238 announcement body renders ordered and unordered lists', () => {
    const html = renderAnnouncementBody('- Satu\n- Dua\n\n1. Tiga\n2. Empat');

    assert.match(html, /<ul><li>Satu<\/li><li>Dua<\/li><\/ul>/);
    assert.match(html, /<ol><li>Tiga<\/li><li>Empat<\/li><\/ol>/);
});

test('wp238 announcement body keeps blank lines as paragraph breaks', () => {
    const html = renderAnnouncementBody('Baris satu\nBaris dua\n\nParagraf baru');

    assert.match(html, /<p>Baris satu<br>Baris dua<\/p>/);
    assert.match(html, /<p>Paragraf baru<\/p>/);
});
