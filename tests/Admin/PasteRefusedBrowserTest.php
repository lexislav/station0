<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;

/**
 * A paste is never lost silently (admin/assets/paste.js): a browser that hands
 * on nothing of a scripted ClipboardEvent, as Firefox does, and an editor that
 * takes nothing at all. Simulated in headless Chrome; with real key presses in
 * a real Firefox: PasteKeysFirefoxTest.
 */
final class PasteRefusedBrowserTest extends TestCase
{
    use HeadlessChrome;

    private const SCENARIOS = <<<'JS'
        const out = [], check = (name, got, want) => out.push({ name, ok: JSON.stringify(got) === JSON.stringify(want), got, want });
        // As in Firefox: `clipboardData` is there, whatever it was given is not.
        const Real = window.ClipboardEvent;
        window.ClipboardEvent = function (type, init) { return new Real(type, Object.assign({}, init, { clipboardData: new DataTransfer() })); };

        /** What a key press would bring. */
        const paste = async (name, data, answer) => {
            const e = new Event('paste', { bubbles: true, cancelable: true });
            Object.defineProperty(e, 'clipboardData', { value: { types: Object.keys(data), items: [], files: [], getData: t => data[t] || '' } });
            into(name);
            texts[name].on.dispatchEvent(e);
            await wait(10);
            if (answer) { const a = ASKED.shift(); answer === 'offline' ? a.fail() : a.answer(answer); }
            await wait(100);
            return [state(name).md, state(name).notice];
        };
        const OWNER = 'application/x-station0-owner', OTHER = location.origin + '/media/blog/other';
        const web = { 'text/html': '<h2>Hi</h2><p>one <b>two</b></p>', 'text/plain': 'Hi\n\none two' };
        const clean = { markdown: '## Hi\n\none **two**', html: '<h2>Hi</h2>\n<p>one <strong>two</strong></p>\n' };
        const slice = { 'text/html': '<p data-pm-slice="1 1 []">one <b>two</b> <img src="lake.jpg" alt="L"></p>', 'text/plain': 'one two', [OWNER]: OTHER };

        make('t', '');
        check('web page', await paste('t', web, clean), ['## Hi\n\none **two**', '']);
        make('t', '', { images: true });
        check('copy from another page', await paste('t', slice), ['one **two** ![L](/media/blog/other/lake.jpg)', '']);

        // The editor takes no formatted paste: the text as plain text, and a word about it.
        const refuse = name => texts[name].on.addEventListener('paste', e => { if (e.s0Paste) e.stopImmediatePropagation(); }, true);
        make('t', ''); refuse('t');
        check('refused: web page', await paste('t', web, clean), ['Hi\n\none two', 'plain']);
        make('t', '', { images: true }); refuse('t');
        check('refused: copy from another page', await paste('t', slice), ['one two', 'plain']);
        make('t', ''); refuse('t');
        check('refused: no plain text on the clipboard', await paste('t', { 'text/html': '<style>p{}</style><p>one <b>two</b></p>' }, clean), ['one two', 'plain']);
        make('t', '', { images: true }); refuse('t');
        const remote = { markdown: 'one ![A](https://cdn.example/a.jpg)', html: '<p>one <img src="https://cdn.example/a.jpg" alt="A"></p>', remoteImages: 1 };
        check('refused: no import offered', [await paste('t', { 'text/html': remote.html, 'text/plain': 'one' }, remote),
            document.querySelectorAll('.paste-notice-actions').length], [['one', 'plain'], 0]);

        // Not even that.
        for (const broken of [() => {}, () => { throw new Error('no'); }]) {
            make('t', 'Before'); refuse('t'); texts.t.ed.insertText = broken;
            check('nothing went in', await paste('t', web, clean), ['Before', 'nothing']);
        }

        // The server answers with nothing, or not at all.
        for (const mode of ['ww', 'md', 'ta']) {
            make('t', '', { mode });
            check('empty answer | ' + mode, await paste('t', web, { markdown: '', html: '' }), ['Hi\n\none two', 'plain']);
            make('t', '', { mode });
            check('offline | ' + mode, await paste('t', web, 'offline'), ['Hi\n\none two', 'error']);
            make('t', '', { mode });
            check('offline, no plain text | ' + mode, await paste('t', { 'text/html': '<p>one <b>two</b></p>' }, 'offline'), ['one two', 'error']);
            make('t', '', { mode });
            check('only a picture | ' + mode, await paste('t', { 'text/html': '<img src="https://cdn.example/a.jpg">', 'text/plain': '' }, { markdown: '', html: '', skippedImages: 1 }), ['', 'skipped 1']);
        }
        check('no script errors', errors, []);
        return out;
        JS;

    public function testThePastedTextIsNeverLostSilently(): void
    {
        $dir  = dirname(__DIR__, 2);
        $page = str_replace('../../../admin/', 'file://' . $dir . '/admin/', (string) file_get_contents($dir . '/tests/js/browser/paste-keys.html'));
        $file = sys_get_temp_dir() . '/s0-paste-' . bin2hex(random_bytes(4)) . '.html';
        file_put_contents($file, $page . '<pre id="result">pending</pre><script>(async () => {' . self::SCENARIOS . '})()'
            . '.catch(e => [{ ok: false, got: String(e && e.stack || e) }])'
            . '.then(rows => { document.getElementById("host").remove(); document.getElementById("result").textContent = JSON.stringify(rows); });</script>');
        try {
            $dom = $this->dumpDom('file://' . $file);
        } finally {
            unlink($file);
        }
        self::assertSame(1, preg_match('~<pre id="result">(.*?)</pre>~s', $dom, $m), 'no result from Chrome');
        $rows = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true);
        self::assertIsArray($rows, $m[1]);
        self::assertSame([], array_values(array_filter($rows, static fn (array $r): bool => !$r['ok'])));
        self::assertGreaterThan(20, count($rows));
    }
}
