/**
 * Outside test finding 208: after a group was taken out of the instructors nobody could tell what
 * happens to the courses its members already lead. The setting says so (the course list follows it:
 * courseStudentView.test.js).
 */
import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

describe('admin settings: instructors', () => {
	it('says next to the picker that existing courses stay with their instructor', () => {
		const source = readFileSync(resolve(__dirname, '../../src/components/AdminSettings.vue'), 'utf8')
		const row = source.slice(source.indexOf('v-model="form.instructors"'))
		expect(row.slice(0, row.indexOf('</div>'))).toContain('Bestehende Kurse bleiben für ihre Kursleitung zugänglich')
	})
})
