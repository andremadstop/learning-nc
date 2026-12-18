/**
 * The pool editor's question list showed raw Markdown ("**Q#188 (PBQ) — …") on the phone.
 * stripMarkdown gives the list a plain-text preview: markers go, words stay, no HTML.
 */
import { describe, it, expect, vi, afterEach } from 'vitest'
import { createApp, nextTick } from 'vue'
import { stripMarkdown } from '../../src/utils/plainMarkdown.js'

vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
vi.mock('../../src/components/QuestionForm.vue', () => ({ default: { name: 'QuestionForm', template: '<div />' } }))
vi.mock('../../src/components/TranslationDialog.vue', () => ({ default: { name: 'TranslationDialog', template: '<div />' } }))
vi.mock('../../src/components/ImportDialog.vue', () => ({ default: { name: 'ImportDialog', template: '<div />' } }))
vi.mock('../../src/components/AIGenerator.vue', () => ({ default: { name: 'AIGenerator', template: '<div />' } }))
vi.mock('../../src/components/AccessibleDialog.vue', () => ({ default: { name: 'AccessibleDialog', template: '<div />' } }))
vi.mock('../../src/components/QuestionScenario.vue', () => ({ default: { name: 'QuestionScenario', template: '<div />' } }))

import axios from '@nextcloud/axios'
import QuestionList from '../../src/components/QuestionList.vue'

globalThis.t = (_app, str, vars) => (vars ? str.replace(/\{(\w+)\}/g, (_, k) => vars[k]) : str)

describe('stripMarkdown', () => {
	it('removes bold around the PBQ heading Andre saw in the list', () => {
		expect(stripMarkdown('**Q#188 (PBQ) — Firewall rules**\nPut the rules in order.'))
			.toBe('Q#188 (PBQ) — Firewall rules\nPut the rules in order.')
	})

	it('removes a bold marker left without its partner', () => {
		expect(stripMarkdown('**Q#188 (PBQ) —\nPut the rules in order.**'))
			.toBe('Q#188 (PBQ) —\nPut the rules in order.')
	})

	it('removes emphasis, strikethrough and inline code but keeps the words', () => {
		expect(stripMarkdown('Is *this one* ~~wrong~~ or `ls -la`?')).toBe('Is this one wrong or ls -la?')
		expect(stripMarkdown('An _important_ word')).toBe('An important word')
	})

	it('keeps underscores and stars that are not emphasis', () => {
		expect(stripMarkdown('Set max_connections in my_config_file')).toBe('Set max_connections in my_config_file')
		expect(stripMarkdown('What does __init__ do?')).toBe('What does __init__ do?')
		expect(stripMarkdown('find / -name *.log -o -name *.txt')).toBe('find / -name *.log -o -name *.txt')
		expect(stripMarkdown('2 * 3 * 4 = 24')).toBe('2 * 3 * 4 = 24')
	})

	it('removes heading markers, also the closing ones of a heading', () => {
		expect(stripMarkdown('## Scenario\nRead this')).toBe('Scenario\nRead this')
		expect(stripMarkdown('### Scenario ###')).toBe('Scenario')
	})

	it('keeps quote and list signs: in shell questions they are syntax (code review 2026-12-18)', () => {
		expect(stripMarkdown('Was ist der Unterschied?\n> datei\n>> datei')).toBe('Was ist der Unterschied?\n> datei\n>> datei')
		expect(stripMarkdown('Ergebnis:\n- 5\n+ x')).toBe('Ergebnis:\n- 5\n+ x')
	})

	it('keeps a closing "#" that ends an ordinary line', () => {
		expect(stripMarkdown('Welches Zeichen zeigt der root-Prompt? #')).toBe('Welches Zeichen zeigt der root-Prompt? #')
	})

	it('keeps stars that are code or arithmetic, not emphasis', () => {
		expect(stripMarkdown('Was bewirkt **kwargs in einer Funktionssignatur?')).toBe('Was bewirkt **kwargs in einer Funktionssignatur?')
		expect(stripMarkdown('2 ** 8 = ?')).toBe('2 ** 8 = ?')
		expect(stripMarkdown('Glob **/*.js')).toBe('Glob **/*.js')
		expect(stripMarkdown('Wie viele Hosts: 2*2*2?')).toBe('Wie viele Hosts: 2*2*2?')
		expect(stripMarkdown('a*b*c')).toBe('a*b*c')
	})

	it('keeps globs, regexes and calls that only look like emphasis or links (second review 2026-12-18)', () => {
		expect(stripMarkdown('Which glob matches **/*.js and src/**/*.ts?')).toBe('Which glob matches **/*.js and src/**/*.ts?')
		expect(stripMarkdown('Match with ^[A-Z](\\d+)$')).toBe('Match with ^[A-Z](\\d+)$')
		expect(stripMarkdown('handlers[i](event)')).toBe('handlers[i](event)')
	})

	it('treats triple backticks with content on the same line as inline code, not as a fence', () => {
		expect(stripMarkdown('```echo hi``` then more\nline2')).toBe('echo hi then more\nline2')
		expect(stripMarkdown('~~~gone~~~ text\nafter')).toBe('~~~gone~~~ text\nafter')
	})

	it('keeps code exactly: inline code and fenced lines go through no marker rule', () => {
		expect(stripMarkdown('Was macht `**kwargs`?')).toBe('Was macht **kwargs?')
		expect(stripMarkdown('```bash\n# iptables -L\n> out.txt\n- item\n```')).toBe('# iptables -L\n> out.txt\n- item')
		expect(stripMarkdown("Was matcht `grep '\\.'`?")).toBe("Was matcht grep '\\.'?")
	})

	it('keeps a "#" that is not a heading', () => {
		expect(stripMarkdown('#188 is the question number')).toBe('#188 is the question number')
		expect(stripMarkdown('Q#188 (PBQ)')).toBe('Q#188 (PBQ)')
	})

	it('turns links and images into their text', () => {
		expect(stripMarkdown('See [RFC 1918](https://example.org/rfc1918) and ![topology](img.png)'))
			.toBe('See RFC 1918 and topology')
	})

	it('drops code fences but keeps the code, and keeps "---" lines (YAML separators)', () => {
		expect(stripMarkdown('Run:\n```bash\niptables -L\n```\n---\nWhat do you see?'))
			.toBe('Run:\niptables -L\n---\nWhat do you see?')
	})

	it('keeps a one-word glob in stars and the root prompt (third review 2026-12-18)', () => {
		expect(stripMarkdown('find /etc -name *conf* -type f')).toBe('find /etc -name *conf* -type f')
		expect(stripMarkdown('Als root:\n# chmod 4755 /usr/bin/x')).toBe('Als root:\n# chmod 4755 /usr/bin/x')
	})

	it('keeps a link target that is not a web address visible', () => {
		expect(stripMarkdown('Siehe [Handbuch](manual.md)')).toBe('Siehe Handbuch (manual.md)')
		expect(stripMarkdown('Siehe [Handbuch](docs/manual.md)')).toBe('Siehe [Handbuch](docs/manual.md)')
		expect(stripMarkdown('Siehe [Doku](https://docs.example/x)')).toBe('Siehe Doku')
	})

	it('keeps backslashes as written: regexes and paths would change meaning', () => {
		expect(stripMarkdown('Use \\*.conf and \\# comments')).toBe('Use \\*.conf and \\# comments')
		expect(stripMarkdown('Was matcht ^\\d+\\.\\d+$ ?')).toBe('Was matcht ^\\d+\\.\\d+$ ?')
		expect(stripMarkdown('\\*not bold\\*')).toBe('\\*not bold\\*')
	})

	it('returns text, never markup', () => {
		expect(stripMarkdown('<b>x</b> **y**')).toBe('<b>x</b> y')
	})

	it('copes with empty and non-string input', () => {
		expect(stripMarkdown(null)).toBe('')
		expect(stripMarkdown(undefined)).toBe('')
		expect(stripMarkdown('')).toBe('')
		expect(stripMarkdown(42)).toBe('42')
		expect(stripMarkdown('plain text')).toBe('plain text')
	})
})

describe('QuestionList: the question text in the list is a plain-text preview', () => {
	let host, app
	afterEach(() => { app?.unmount(); host?.remove() })

	it('shows the words of a Markdown question without the markers, as text', async () => {
		const questions = [{ id: 188, pool_id: 7, text: '**Q#188 (PBQ) — Firewall** with <b>tag</b>', question_type: 'single', answers: [] }]
		axios.get.mockImplementation((url) => {
			if (url.endsWith('/questions')) return Promise.resolve({ data: { questions, total: 1 } })
			return Promise.resolve({ data: { available: false } })
		})
		host = document.createElement('div')
		document.body.appendChild(host)
		app = createApp(QuestionList, { poolId: 7, poolName: 'Netze', readonly: true })
		app.config.globalProperties.t = globalThis.t
		app.config.warnHandler = () => {}
		app.mount(host)
		for (let i = 0; i < 5; i++) { await Promise.resolve(); await nextTick() }

		const text = host.querySelector('.question-item[data-question-id="188"] .question-text')
		expect(text.textContent).toBe('Q#188 (PBQ) — Firewall with <b>tag</b>')
		// no HTML is rendered from the question text
		expect(text.querySelector('b')).toBeNull()
	})
})
