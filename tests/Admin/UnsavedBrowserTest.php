<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Support\ContentVersion;
use Station0\Support\Revision;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Unsaved text (admin/assets/unsaved.js) in the forms the app renders, run
 * in headless Chrome: what counts as a change, when leaving asks, and a save
 * after the session ended. The page is opened from a file, so the check's
 * answers are stubbed; what the form posts in the end goes back to the app.
 */
final class UnsavedBrowserTest extends TestCase
{
    use BootsApp;
    use HeadlessChrome;

    private const FIELDS = <<<'YAML'
        fields:
          subtitle: { type: text, label: Subtitle }
          story: { type: markdown, label: Story }
          price: { type: number, label: Price }
          hot: { type: boolean, label: Hot }
          tint: { type: color, label: Tint }
          hero: { type: image, label: Hero }
          size: { type: select, label: Size, options: [s, m] }
          tags: { type: select, label: Tags, multiple: true, options: [a, b, c] }
        YAML;

    /**
     * Helpers of every scenario. `asks()` = the browser would ask on leaving;
     * `answers` = what the sign-in check says next (the last one stays).
     */
    private const HELPERS = <<<'JS'
        const $ = s => document.querySelector(s), $$ = s => [...document.querySelectorAll(s)];
        const wait = (ms = 600) => new Promise(r => setTimeout(r, ms));
        const form = $('form[data-unsaved]'), save = $('#save-btn'), dialog = $('#session-dialog');
        const asks = () => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; };
        const type = (el, text) => { el.focus(); el.value = text; el.dispatchEvent(new Event('input', { bubbles: true })); };
        const button = name => $$('#session-dialog [data-session="' + name + '"]').find(b => !b.hidden);
        const me = { signedIn: true, user: form.dataset.user, email: 'ed@example.com', csrf: { name: 'NEWNAME', value: 'NEWVALUE' } };
        let answers = [me], checks = 0;
        window.fetch = async url => {
            if (!String(url).endsWith('/login/status')) throw new TypeError('offline');
            checks++;
            const a = answers.length > 1 ? answers.shift() : answers[0];
            if (a === 'offline') throw new TypeError('offline');
            return { ok: a !== 'broken', status: 500, json: async () => a };
        };
        window.confirm = () => true;
        // Waits for a state, not for a time; gives up loudly.
        const until = async (what, ok) => { for (let i = 0; i < 200; i++) { if (ok()) return; await wait(25); } throw new Error('never: ' + what); };
        // --dump-dom draws no frames, and Chrome fires a dialog's `close` with a frame.
        const closed = d => setTimeout(() => { if (!d.open) d.dispatchEvent(new Event('close')); }, 50);
        const posted = [];
        window.addEventListener('submit', e => { if (e.target.method === 'dialog') { closed(e.target.closest('dialog')); return; } e.preventDefault(); posted.push({ id: e.target.id, target: e.target.target, data: [...new FormData(e.target, e.submitter)] }); });
        const out = {};
        JS;

    private function site(): void
    {
        $this->boot([], Role::ADMIN, null, function (TestSite $site): void {
            $site->configure(['languages' => ['cs' => ['label' => 'Čeština'], 'en' => ['label' => 'English']]]);
            $rows = "  rows:\n    type: list\n    label: Rows\n    item:\n      name: { type: text, label: Name }\n      note: { type: markdown, label: Note }\n";
            $site->write('site/templates/page.blocks.yaml', self::FIELDS . "\n" . $rows . "allowedBlocks: [text, quote, columns]\n");
            $site->write('site/templates/other.twig', '{{ content|raw }}');
            $site->write('site/templates/blocks/text/schema.yaml', "label: Text\nfields:\n  body: { type: textarea, label: Text }\n");
            $site->write('site/templates/blocks/quote/schema.yaml', "label: Quote\nfields:\n  text: { type: text, label: Text }\n");
            $site->write('site/templates/blocks/quote/template.twig', '<q>{{ block.text }}</q>');
            $page = "Title: About\nStatus: published\nStory: |\n  * one\n  * two\nPrice: 1.5\nTint: '#ff0000'\nTags:\n  - a\nRows:\n  - name: One\n    note: '*x*'\n  - name: Two\n---\n"
                . "- type: text\n  body: |\n    * a\n    * b\n- type: quote\n  text: Hi\n- type: columns\n  layout: 1-1\n  columns:\n    - blocks: [{ type: quote, text: In }]\n    - blocks: []\n";
            $site->write('site/content/pages/about/page.txt', $page);
            $site->write('site/content/pages/about/page.en.txt', "Title: About EN\nStatus: published\n---\n");
            $site->write('site/content/collections/products/_collection.yaml', "label: Products\ntitle: { from: '{subtitle} {size}', input: editable }\n" . self::FIELDS . "\n");
            $site->write('site/content/collections/products/chair/item.txt', "Title: Oak s\nSubtitle: Oak\nSize: s\nStory: |\n  * one\nTags:\n  - a\nStatus: published\n---\n* a\n");
            $site->write('site/content/collections/plain/_collection.yaml', "label: Plain\ntitle: '{subtitle}'\n" . self::FIELDS . "\n");
            $site->write('site/content/collections/plain/old/item.txt', "Title: Old pattern\nSubtitle: Pine\nStatus: published\n---\n");
        });
    }

    /** `out` after $js (an async function body) ran in $html. */
    private function scenario(string $html, string $js): array
    {
        $assets = 'file://' . dirname(__DIR__, 2) . '/admin/assets/';
        $html = (string) preg_replace('#(src|href)="/admin/assets/([^"?]+)[^"]*"#', '$1="' . $assets . '$2"', $html);
        $run = '<script>window.addEventListener("load", async () => {' . self::HELPERS . ' try { await wait();' . $js
            . '; window.OUT = out; } catch (e) { window.OUT = { error: String(e.stack) + JSON.stringify([out, posted.length, checks, dialog.open, dialog.dataset.state, [...form.querySelectorAll(":invalid")].map(x => x.outerHTML.slice(0, 200))]) }; }'
            . 'const p = document.createElement("pre"); p.id = "result"; p.textContent = JSON.stringify(window.OUT); document.body.append(p); });</script>';
        $this->site->write('form.html', str_replace('</body>', $run . '</body>', $html));
        $dom = $this->dumpDom('file://' . $this->site->dir . '/form.html');
        self::assertSame(1, preg_match('~<pre id="result">(.*?)</pre>~s', $dom, $m), 'the scenario did not finish');
        $out = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('error', $out, $out['error'] ?? '');
        return $out;
    }

    private function form(string $url): string
    {
        return (string) $this->get($this->reboot(), $url)->getBody();
    }

    /** Looking around is not a change: the forms stay clean, Save stays off. */
    public function testLookingAroundIsNotAChange(): void
    {
        $this->site();
        $look = <<<'JS'
            $$('.edit-tab').forEach(t => t.click());
            $$('.block-header').forEach(h => h.dispatchEvent(new MouseEvent('dblclick', { bubbles: true })));
            $$('.block-add-toggle').slice(0, 1).forEach(b => { b.click(); b.click(); });
            $$('.md-preview, .block-lazy').forEach(p => p.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true })));
            $$('.chip-input').forEach(i => { type(i, 'b'); type(i, ''); });
            $$('#page-address [data-reveal]').forEach(b => b.click());
            const search = document.createElement('input'); document.body.append(search); type(search, 'filter');
            await wait(1000);
            out.asks = asks(); out.disabled = save.disabled;
            JS;
        foreach (['/admin/pages/about/edit', '/admin/pages/about/edit?lang=en', '/admin/collections/products/chair/edit'] as $url) {
            self::assertSame(['asks' => false, 'disabled' => true], $this->scenario($this->form($url), $look), $url);
        }
        // Save is offered without a change where there is something to store: the title of a changed pattern, a missing translation.
        foreach (['/admin/collections/plain/old/edit', '/admin/collections/products/chair/edit?lang=en', '/admin/pages/blog/edit?lang=en'] as $url) {
            self::assertSame(['asks' => false, 'disabled' => false], $this->scenario($this->form($url), $look), $url);
        }
    }

    /** Every kind of change turns Save on and makes leaving ask; taken back, neither. */
    public function testEveryChangeCounts(): void
    {
        $this->site();
        $each = <<<'JS'
            for (const [name, change, undo] of cases) {
                await change(); await wait();
                out[name] = [asks(), !save.disabled];
                await undo(); document.dispatchEvent(new Event('input')); await wait();
                out[name].push(asks(), !save.disabled);
            }
            JS;
        $value = "const val = (sel, v) => { let was; return [() => { const el = $(sel); was = el.value; type(el, v); }, () => type($(sel), was)]; };";
        $page = $this->scenario($this->form('/admin/pages/about/edit'), $value . <<<'JS'
            let node, next;
            const cases = [
                ['title', ...val('#page-title', 'New')],
                ['field', ...val('[data-field="subtitle"]', 'New')],
                ['block field', ...val('.block-item [data-field="text"]', 'New')],
                ['boolean', () => $('[data-field="hot"]').click(), () => $('[data-field="hot"]').click()],
                ['row removed', () => { node = $('.list-item'); next = node.nextSibling; $('.list-item-remove').click(); }, () => next.parentNode.insertBefore(node, next)],
                ['row added', () => $('.list-item-add').click(), () => $$('.list-item').pop().remove()],
                ['row moved', () => $('.list-item-handle').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true })),
                    () => $$('.list-item-handle')[1].dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true }))],
                ['block moved', () => $('.block-down').click(), () => $$('#block-list > .block-item > .block-header .block-up')[1].click()],
                ['chip removed', () => { node = $('.chip-list > .chip'); next = node.parentNode; $('.chip-remove').click(); }, () => next.append(node)],
                ['image', ...val('.img-field-name', 'a.jpg')],
                ['layout', () => $('.layout-opt[data-layout="1-2"]').click(), () => $('.layout-opt[data-layout="1-1"]').click()],
                ['block removed', () => { node = $('#block-list > [data-type="quote"]'); next = node.nextSibling; node.querySelector('.block-remove').click(); }, () => next.parentNode.insertBefore(node, next)],
            ];
            JS . $each);
        $item = $this->scenario($this->form('/admin/collections/products/chair/edit'), $value . <<<'JS'
            let node, next;
            const cases = [
                ['title', ...val('#f-title', 'New')],
                ['field', ...val('[name="price"]', '3')],
                ['body', ...val('#f-body', 'New')],
                ['slug', ...val('#f-slug', 'new')],
                ['chip removed', () => { node = $('.chip-list > .chip'); next = node.parentNode; $('.chip-remove').click(); }, () => next.append(node)],
            ];
            JS . $each);
        self::assertCount(12, $page);
        self::assertCount(5, $item);
        foreach ([$page, $item] as $results) {
            foreach ($results as $name => $result) {
                self::assertSame([true, true, false, false], $result, $name);
            }
        }
    }

    /** Rich text of a text block and of a markdown field, typed in the editor. */
    public function testTypingInTheEditorsCounts(): void
    {
        $this->site();
        foreach (['.block-editor', '.md-editor'] as $editor) {
            $out = $this->scenario($this->form('/admin/pages/about/edit'), <<<JS
                const pm = \$('{$editor} .toastui-editor-ww-container .ProseMirror');
                pm.focus(); document.execCommand('insertText', false, 'Typed'); await wait();
                out.asks = asks(); out.disabled = save.disabled;
                JS);
            self::assertSame(['asks' => true, 'disabled' => false], $out, $editor);
        }
    }

    public function testANewPageIsUnsavedOnceTyped(): void
    {
        $this->site();
        $out = $this->scenario($this->form('/admin/pages/new'), <<<'JS'
            out.fresh = [asks(), save.disabled];
            type($('#page-title'), 'New'); await wait();
            out.typed = [asks(), save.disabled];
            type($('#page-title'), ''); await wait();
            out.empty = [asks(), save.disabled];
            JS);
        self::assertSame(['fresh' => [false, true], 'typed' => [true, false], 'empty' => [false, true]], $out);
    }

    /** 422 / template switch: the server hands the input back, it is not stored. */
    public function testAReRenderedFormIsUnsaved(): void
    {
        $this->site();
        $ask = 'out.asks = asks(); out.disabled = save.disabled;';
        $post = ['title' => '', 'slug' => 'about', 'template' => 'page', 'visibility_status' => 'published', 'base_version' => '0123456789abcdef'];
        foreach ([[], ['title' => 'T', 'template' => 'other', 'retemplate' => '1']] as $extra) {
            $html = (string) $this->post($this->reboot(), '/admin/pages/about/update', $extra + $post, '/admin/pages/about/edit')->getBody();
            self::assertSame(['asks' => true, 'disabled' => false], $this->scenario($html, $ask));
        }
        // An edit conflict (409): "discard my changes" is an answer already, no second question.
        $html = (string) $this->post($this->reboot(), '/admin/pages/about/update', ['title' => 'T'] + $post, '/admin/pages/about/edit')->getBody();
        self::assertSame(['before' => true, 'after' => false], $this->scenario($html, <<<'JS'
            out.before = asks();
            const a = $('.edit-conflict a'); a.removeAttribute('href'); a.click();
            out.after = asks();
            JS));
        $html = (string) $this->post($this->reboot(), '/admin/collections/products/chair/update', ['title' => 'T', 'slug' => 'chair', 'base_version' => '0123456789abcdef'], '/admin/collections/products/chair/edit')->getBody();
        self::assertSame(['asks' => true, 'disabled' => false], $this->scenario($html, $ask));
    }

    public function testSavingAndAConfirmedDeleteDoNotAsk(): void
    {
        $this->site();
        $out = $this->scenario($this->form('/admin/collections/products/chair/edit'), <<<'JS'
            type($('#f-body'), 'New'); await wait();
            save.click(); save.click(); await wait();
            out.save = [asks(), posted.length, checks];
            $('#f-body').value += '!'; await wait(16000);        // the save never replaced the page
            out.later = asks();
            $('[form="delete-item-form"]').click(); await wait();
            out.delete = [asks(), posted.length, posted[1].id];
            JS);
        self::assertSame(['save' => [false, 1, 1], 'later' => true, 'delete' => [false, 2, 'delete-item-form']], $out);
    }

    /** Signed out: the text stays; back to the form, signed in again, saved with the new token. */
    public function testAnExpiredSessionKeepsTheTextAndALaterSaveStoresIt(): void
    {
        $this->site();
        $out = $this->scenario($this->form('/admin/pages/about/edit'), <<<'JS'
            type($('#page-title'), 'Kept title'); type($('.block-item [data-field="text"]'), 'Kept words');
            await until('Save on', () => !save.disabled);
            const shows = state => dialog.open && dialog.dataset.state === state;
            answers = [{ signedIn: false }];
            $('#page-title').focus();
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 's', metaKey: true, bubbles: true, cancelable: true }));
            await until('asked', () => shows('signedout'));
            out.dialog = [document.activeElement.textContent.trim(), posted.length];
            button('retry').click();
            await until('no change', () => button('again').textContent !== '');
            out.retry = [dialog.open, posted.length];
            button('back').click();
            await until('back', () => !dialog.open && document.activeElement.id === 'page-title');
            out.back = [$('#page-title').value, asks(), save.disabled];
            save.click();
            await until('asked again', () => shows('signedout'));
            dialog.dispatchEvent(new Event('close'));            // the first dialog's own event, late
            answers = [me];
            window.dispatchEvent(new Event('focus'));
            await until('seen the sign-in', () => shows('ok'));
            out.returned = [button('continue').textContent, posted.length];
            button('continue').click();
            await until('saved', () => posted.length > 0);
            out.saved = [dialog.open, posted.length, asks()];
            out.data = posted[0].data;
            JS);
        self::assertSame(['Sign in (new tab)', 0], $out['dialog']);
        self::assertSame([true, 0], $out['retry']);
        self::assertSame(['Kept title', true, false], $out['back']);
        self::assertSame(['Save', 0], $out['returned'], 'signed in again: saving stays the editor\'s click');
        self::assertSame([false, 1, false], $out['saved']);

        $data = array_column($out['data'], 1, 0);
        self::assertSame(['NEWNAME', 'NEWVALUE'], [$data['csrf_name'], $data['csrf_value']]);
        unset($data['csrf_name'], $data['csrf_value']);
        $res = $this->post($this->reboot(), '/admin/pages/about/update', $data, '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        $stored = (string) file_get_contents($this->site->dir . '/site/content/pages/about/page.txt');
        self::assertStringContainsString('Title: Kept title', $stored);
        self::assertStringContainsString('Kept words', $stored);
    }

    /**
     * The dialog's `close` event comes with a frame, so it may arrive while the
     * next save is being checked or asked about: neither may be given up. And
     * what happens while an answer is on its way counts.
     */
    public function testNothingIsLostToALateEventOrAnswer(): void
    {
        $this->site();
        $html  = $this->form('/admin/pages/about/edit');
        $start = <<<'JS'
            // Answers are given by hand, in order.
            const open = [];
            window.fetch = async () => { const a = await new Promise(r => open.push(r)); return { ok: true, json: async () => a }; };
            const asked = () => until('check', () => open.length > 0);
            const answer = async a => { await asked(); open.shift()(a); };
            const out0 = { signedIn: false }, late = () => dialog.dispatchEvent(new Event('close'));
            const shows = state => until(state, () => dialog.open && dialog.dataset.state === state);
            const saved = () => until('saved', () => posted.length > 0);
            type($('#page-title'), 'Mine'); await until('Save on', () => !save.disabled);
            save.click(); await answer(out0); await shows('signedout');
            JS;
        foreach ([
            'late close event' => <<<'JS'
                button('back').click();
                save.click(); await asked(); late();                 // the next save is being checked
                await answer(out0); await shows('signedout');
                late();                                              // and asked about
                button('retry').click(); await answer(me); await saved();
                JS,
            'back from the sign-in while an older answer is on its way' => <<<'JS'
                button('retry').click(); await asked();
                window.dispatchEvent(new Event('focus'));
                await answer(out0); await answer(me); await saved();
                JS,
            'the click that brought the focus' => <<<'JS'
                window.dispatchEvent(new Event('focus')); await answer(me); await shows('ok');
                window.dispatchEvent(new Event('focus')); await asked();
                button('continue').click();
                await answer(me); await answer(me); await saved();
                JS,
            'Esc' => <<<'JS'
                dialog.close(); late();
                save.click(); await answer(me); await saved();
                JS,
        ] as $case => $js) {
            $out = $this->scenario($html, $start . $js . 'out.end = [dialog.open, open.length, posted.length];');
            self::assertSame(['end' => [false, 0, 1]], $out, $case);
        }
    }

    public function testAnotherAccountIsNamedAndNothingIsPosted(): void
    {
        $this->site();
        $out = $this->scenario($this->form('/admin/pages/about/edit'), <<<'JS'
            type($('#page-title'), 'Mine'); await wait();
            answers = [{ ...me, user: 99, email: 'other@example.com' }];
            save.click(); await wait();
            out.state = [dialog.open, dialog.dataset.state, posted.length, $('#page-title').value];
            out.text = $('#session-text').innerText;
            JS);
        self::assertSame([true, 'other', 0, 'Mine'], $out['state']);
        self::assertStringContainsString('ed@example.com', $out['text']);
        self::assertStringContainsString('other@example.com', $out['text']);
    }

    /** No answer never blocks saving for good: a new tab takes the save, this one keeps the text. */
    public function testNoAnswerOffersASaveInANewTab(): void
    {
        $this->site();
        foreach (['"offline"', '"broken"', '{}'] as $answer) {
            $out = $this->scenario($this->form('/admin/pages/about/edit'), <<<JS
                type(\$('#page-title'), 'Mine'); await wait();
                answers = [{$answer}];
                save.click(); await wait();
                out.state = [dialog.open, dialog.dataset.state, posted.length];
                button('new-tab').click(); await wait();
                out.tab = [dialog.open, posted[0].target, form.target, asks()];
                JS);
            self::assertSame(['state' => [true, 'failed', 0], 'tab' => [false, '_blank', '', true]], $out, $answer);
        }
    }

    /** A template switch the editor gave up on (signed out) must not ride on the next save. */
    public function testACancelledTemplateSwitchIsForgotten(): void
    {
        $this->site();
        $out = $this->scenario($this->form('/admin/pages/blog/edit'), <<<'JS'
            answers = [{ signedIn: false }];
            const sel = $('#template-select');
            sel.value = 'other'; sel.dispatchEvent(new Event('change', { bubbles: true })); await wait();
            $('#template-switch-dialog [value="switch"]').click(); await wait();
            out.asked = [dialog.open, posted.length];
            button('back').click(); await wait();
            answers = [me]; type($('#page-title'), 'T'); await wait(); save.click(); await wait();
            const names = posted[0].data.map(d => d[0]);
            out.saved = [names.includes('retemplate'), posted[0].data.find(d => d[0] === 'template')[1]];
            JS);
        self::assertSame(['asked' => [true, 0], 'saved' => [false, 'page']], $out);
    }

    /** Publishing a proposal posts a form of its own: text typed above it would go, so that asks. */
    public function testPublishingAProposalAsksOnlyWithTypedText(): void
    {
        $this->site();
        $live = $this->site->dir . '/site/content/pages/blog/page.txt';
        Revision::write(Revision::fileFor($live), Revision::PENDING, 7, ContentVersion::of($live), null, ['Title' => 'Proposed'], 'Text');
        $html = $this->form('/admin/pages/blog/edit');
        foreach (['' => false, "type($('#page-title'), 'Typed'); await wait();" => true] as $first => $asks) {
            $out = $this->scenario($html, $first . <<<'JS'
                $('#revision-publish').click(); await wait();
                out.posted = [posted.length, posted[0].id]; out.asks = asks();
                JS);
            self::assertSame(['posted' => [1, 'revision-form'], 'asks' => $asks], $out);
        }
    }
}
