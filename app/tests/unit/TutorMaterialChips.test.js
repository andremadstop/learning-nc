import { describe, expect, it } from 'vitest'
import { mount } from './helpers/mountLite.js'
import TutorMaterialChips from '../../src/components/tutor/TutorMaterialChips.vue'

const item = (n, extra = {}) => ({ ref: 'm' + String(n).repeat(32), kind: 'document', origin: 'course_material', title: 'Doc ' + n, detail: null, ...extra })

describe('TutorMaterialChips', () => {
	it('renders one chip per item with an origin badge', () => {
		const w = mount(TutorMaterialChips, { props: { items: [item(1), item(2, { origin: 'pool_feedback', kind: 'tip', title: 'Key' })] } })
		expect(w.text()).toContain('Material for this card')
		expect(w.findAll('button')).toHaveLength(2)
		expect(w.text()).toContain('Doc 1')
		expect(w.text()).toContain('Course material')
		expect(w.text()).toContain('Card feedback')
	})

	it('emits open with the ref on click', async () => {
		const w = mount(TutorMaterialChips, { props: { items: [item(3)] } })
		await w.find('button').trigger('click')
		expect(w.emitted('open')).toEqual([['m' + '3'.repeat(32)]])
	})

	it('disables the chips while busy', () => {
		const w = mount(TutorMaterialChips, { props: { items: [item(1)], busy: true } })
		expect(w.find('button').attributes('disabled')).toBeDefined()
	})

	it('renders nothing without items', () => {
		const w = mount(TutorMaterialChips, { props: { items: [] } })
		expect(w.text()).toBe('')
		expect(w.findAll('button')).toHaveLength(0)
	})
})
