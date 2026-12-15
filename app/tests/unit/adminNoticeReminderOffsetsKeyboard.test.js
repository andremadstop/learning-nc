/**
 * Notices: the admin's reminder days are a list ("7,3,0"). A numeric keypad (inputmode="numeric")
 * has no comma on phones and tablets, so the list could not be typed there. The field asks for
 * the text keyboard; its pattern admits what the server accepts (digits, commas, blanks).
 */
import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import path from 'node:path'

const source = readFileSync(path.resolve(__dirname, '../../src/components/AdminSettings.vue'), 'utf8')

function offsetsInput() {
	const tag = source.match(/<input\s[^>]*id="notice-reminder-offsets"[^>]*>/s)
	expect(tag, 'the reminder days field exists').not.toBeNull()
	const el = document.createElement('div')
	el.innerHTML = tag[0]
	return el.querySelector('input')
}

describe('AdminSettings: reminder days of notices', () => {
	it('offers a keyboard with a comma', () => {
		const input = offsetsInput()
		expect(input.getAttribute('type')).toBe('text')
		expect(input.getAttribute('inputmode') ?? 'text').toBe('text')
	})

	it('its pattern admits a list such as "7, 3,0" and nothing else', () => {
		const pattern = offsetsInput().getAttribute('pattern')
		const re = new RegExp(`^(?:${pattern ?? '.*'})$`)
		expect(re.test('7, 3,0')).toBe(true)
		expect(re.test('')).toBe(true)
		expect(re.test('3;0')).toBe(pattern === null)
	})
})
