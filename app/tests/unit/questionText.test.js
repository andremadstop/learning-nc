/**
 * Learners saw raw Markdown in Training, Exam, Leitner and SmartQueue ("**Frage 1:**").
 * QuestionText shows the clear markers as formatting, as Vue nodes, never as HTML, and keeps
 * everything that only looks like Markdown (code, shell, regex, arithmetic) exactly.
 */
import { describe, it, expect, afterEach } from 'vitest'
import { createApp, nextTick } from 'vue'
import QuestionText from '../../src/components/QuestionText.vue'
import { parseQuestionMarkdown } from '../../src/utils/plainMarkdown.js'

describe('parseQuestionMarkdown', () => {
	it('builds strong, em, s and code nodes', () => {
		expect(parseQuestionMarkdown('**Frage 1:** Was macht `ls -la`? *ganz kurz* ~~alt~~')).toEqual([
			{ type: 'strong', children: [{ type: 'text', text: 'Frage 1:' }] },
			{ type: 'text', text: ' Was macht ' },
			{ type: 'code', text: 'ls -la' },
			{ type: 'text', text: '? ' },
			{ type: 'em', children: [{ type: 'text', text: 'ganz kurz' }] },
			{ type: 'text', text: ' ' },
			{ type: 's', children: [{ type: 'text', text: 'alt' }] },
		])
	})

	it('nests emphasis inside strong and keeps code inside it', () => {
		expect(parseQuestionMarkdown('**Achtung *genau jetzt* `rm`**')).toEqual([
			{ type: 'strong', children: [
				{ type: 'text', text: 'Achtung ' },
				{ type: 'em', children: [{ type: 'text', text: 'genau jetzt' }] },
				{ type: 'text', text: ' ' },
				{ type: 'code', text: 'rm' },
			] },
		])
	})

	it('makes a fenced block one pre node with its lines exactly', () => {
		expect(parseQuestionMarkdown('Run:\n```bash\n# iptables -L\n  > out.txt\n```\nWhat now?')).toEqual([
			{ type: 'text', text: 'Run:\n' },
			{ type: 'pre', text: '# iptables -L\n  > out.txt' },
			{ type: 'text', text: '\nWhat now?' },
		])
	})

	it('treats an unclosed fence as code to the end', () => {
		expect(parseQuestionMarkdown('```\na *b* c')).toEqual([{ type: 'pre', text: 'a *b* c' }])
	})

	it('shows a heading as bold', () => {
		expect(parseQuestionMarkdown('## Szenario\nText')).toEqual([
			{ type: 'strong', children: [{ type: 'text', text: 'Szenario' }] },
			{ type: 'text', text: '\nText' },
		])
	})

	it('keeps text that only looks like Markdown as one text node', () => {
		for (const t of ['find -name *conf*', '# chmod 4755 x', 'a: 1\n---\nb: 2', '2*2*2', '**kwargs', 'src/**/*.ts', "grep '\\.'", '^[A-Z](\\d+)$', '> datei\n- 5']) {
			expect(parseQuestionMarkdown(t)).toEqual([{ type: 'text', text: t }])
		}
	})

	it('makes a link node only for http, https and mailto', () => {
		expect(parseQuestionMarkdown('[Doku](https://docs.example/x)')).toEqual([{ type: 'link', text: 'Doku', href: 'https://docs.example/x' }])
		expect(parseQuestionMarkdown('[x](javascript:alert(1))')).toEqual([{ type: 'text', text: 'x (javascript:alert(1))' }])
	})

	it('keeps every star of globs with spaces between them (fourth review 2026-12-18)', () => {
		for (const t of ['ls /tmp/*conf* /etc/*conf*', 'find -name *conf -o -name *old*', 'echo *foo\nbar*']) {
			expect(parseQuestionMarkdown(t)).toEqual([{ type: 'text', text: t }])
		}
	})

	it('gives a link label its inline code and escapes back as text', () => {
		expect(parseQuestionMarkdown('[`ls`](https://x.de)')).toEqual([{ type: 'link', text: 'ls', href: 'https://x.de' }])
		expect(parseQuestionMarkdown('[a\\*b](https://x.de)')).toEqual([{ type: 'link', text: 'a\\*b', href: 'https://x.de' }])
	})

	it('ignores private-use characters in the input instead of reading them as markers', () => {
		expect(parseQuestionMarkdown('a\uE010b\uE0000\uE001c')).toEqual([{ type: 'text', text: 'ab0c' }])
	})
})

describe('QuestionText', () => {
	let host, app
	afterEach(() => { app?.unmount(); host?.remove() })
	const mount = async (props) => {
		host = document.createElement('div')
		document.body.appendChild(host)
		app = createApp(QuestionText, props)
		app.mount(host)
		await nextTick()
		return host.firstElementChild
	}

	it('renders the formatting as elements', async () => {
		const el = await mount({ text: '**Frage 1:** Was macht `ls -la`?\n```\necho hi\n```', tag: 'div' })
		expect(el.tagName).toBe('DIV')
		expect(el.querySelector('strong').textContent).toBe('Frage 1:')
		expect(el.querySelector('code.qmd-code').textContent).toBe('ls -la')
		expect(el.querySelector('pre.qmd-pre').textContent).toBe('echo hi')
	})

	it('shows no empty line around a code block', async () => {
		const el = await mount({ text: 'Run:\n```\nls\n```\nWhat now?', tag: 'div' })
		expect(el.textContent).toBe('Run:lsWhat now?')
	})

	it('never turns question text into HTML', async () => {
		const el = await mount({ text: '<img src=x onerror="alert(1)"> **fett <b>x</b> ende**' })
		expect(el.querySelector('img')).toBeNull()
		expect(el.querySelector('b')).toBeNull()
		expect(el.querySelector('strong').textContent).toBe('fett <b>x</b> ende')
		expect(el.textContent).toBe('<img src=x onerror="alert(1)"> fett <b>x</b> ende')
	})

	it('renders a safe link that opens outside the app', async () => {
		const el = await mount({ text: 'Details: [Doku](https://docs.example/x)' })
		const a = el.querySelector('a')
		expect(a.getAttribute('href')).toBe('https://docs.example/x')
		expect(a.getAttribute('rel')).toBe('noopener noreferrer')
		expect(a.getAttribute('target')).toBe('_blank')
	})

	it('renders nothing for an empty text', async () => {
		const el = await mount({ text: null })
		expect(el.textContent).toBe('')
	})
})
