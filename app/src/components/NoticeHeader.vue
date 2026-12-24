<template>
	<section class="notice-header" data-test="notice-header">
		<!-- Instructors: state first (draft or published), then the text and the deadline. -->
		<template v-if="editable && notice">
			<div
				v-if="!isPublished"
				class="notice-header__draft"
				role="status"
				data-test="notice-draft">
				<p class="notice-header__draft-text">
					<strong>{{ t('learning', 'Entwurf') }}</strong>
					{{ t('learning', 'Nur Lehrkräfte sehen diesen Aushang. Lade mindestens ein Dokument hoch und veröffentliche ihn dann.') }}
				</p>
				<NcButton
					v-if="!confirmPublish"
					variant="primary"
					data-test="notice-publish"
					:disabled="!canPublish || dirty || busy"
					@click="confirmPublish = true">
					{{ t('learning', 'Veröffentlichen') }}
				</NcButton>
				<div v-else class="notice-header__confirm" data-test="notice-publish-confirm">
					<p>{{ t('learning', 'Jetzt veröffentlichen? Betroffene Personen: {n}', { n: notice.active_assignees || 0 }) }}</p>
					<NcButton variant="primary" data-test="notice-publish-yes" :disabled="busy || dirty" @click="publish">
						{{ t('learning', 'Jetzt veröffentlichen') }}
					</NcButton>
					<NcButton variant="tertiary" :disabled="busy" @click="confirmPublish = false">
						{{ t('learning', 'Abbrechen') }}
					</NcButton>
				</div>
				<p v-if="!canPublish" class="notice-header__hint" data-test="notice-publish-needs-document">
					{{ t('learning', 'Zum Veröffentlichen fehlt noch ein Dokument.') }}
				</p>
				<p v-else-if="dirty" class="notice-header__hint" data-test="notice-publish-needs-save">
					{{ t('learning', 'Speichere zuerst deine Änderungen, dann kannst du veröffentlichen.') }}
				</p>
			</div>
			<p v-else class="notice-header__published" data-test="notice-published">
				{{ t('learning', 'Veröffentlicht am {date}', { date: formatDate(notice.published_at) }) }}
			</p>
			<p v-if="isPublished && notice.pending_access > 0" class="notice-header__error" role="status" data-test="notice-pending-access">
				{{ t('learning', 'Zugewiesen, aber noch ohne Zugang: {n}. Jeder Abgleich versucht es erneut, die Frist beginnt erst mit dem Zugang.', { n: notice.pending_access }) }}
			</p>

			<div class="notice-header__editor">
				<div class="notice-header__editor-head">
					<label :for="'notice-body-' + courseId" class="notice-header__label">{{ t('learning', 'Text des Aushangs') }}</label>
					<div class="notice-header__tabs" role="group" :aria-label="t('learning', 'Ansicht')">
						<NcButton
							:variant="mode === 'write' ? 'secondary' : 'tertiary'"
							:aria-pressed="mode === 'write' ? 'true' : 'false'"
							data-test="notice-mode-write"
							@click="mode = 'write'">
							{{ t('learning', 'Schreiben') }}
						</NcButton>
						<NcButton
							:variant="mode === 'preview' ? 'secondary' : 'tertiary'"
							:aria-pressed="mode === 'preview' ? 'true' : 'false'"
							data-test="notice-mode-preview"
							@click="mode = 'preview'">
							{{ t('learning', 'Vorschau') }}
						</NcButton>
					</div>
				</div>
				<textarea
					v-if="mode === 'write'"
					:id="'notice-body-' + courseId"
					v-model="form.body"
					class="notice-header__textarea"
					rows="8"
					:maxlength="maxBody"
					data-test="notice-body"
					:aria-describedby="'notice-body-count-' + courseId" />
				<!-- eslint-disable-next-line vue/no-v-html -- markdown-it html:false + DOMPurify (materialMarkdown.js) -->
				<div v-else class="notice-header__body" data-test="notice-preview" v-html="previewHtml" />
				<p :id="'notice-body-count-' + courseId" class="notice-header__count" :class="{ 'notice-header__count--over': form.body.length > maxBody }">
					{{ t('learning', '{count} von {max} Zeichen', { count: form.body.length, max: maxBody }) }}
				</p>
			</div>

			<div class="notice-header__settings">
				<label class="notice-header__field">
					<span class="notice-header__label">{{ t('learning', 'Frist in Tagen') }}</span>
					<input
						v-model.number="form.deadlineDays"
						type="number"
						min="1"
						max="365"
						step="1"
						data-test="notice-deadline">
				</label>
				<label class="notice-header__field">
					<span class="notice-header__label">{{ t('learning', 'Erinnerungen (Tage vor der Frist)') }}</span>
					<input
						v-model="form.reminders"
						type="text"
						inputmode="numeric"
						placeholder="3,0"
						data-test="notice-reminders">
				</label>
			</div>
			<p v-if="isPublished" class="notice-header__hint">
				{{ t('learning', 'Eine geänderte Frist gilt für Runden, die ab jetzt beginnen. Laufende Fristen bleiben, wie sie sind.') }}
			</p>
			<p class="notice-header__hint">
				{{ t('learning', 'Leer lassen = Vorgabe aus den Admin-Einstellungen. Erlaubt sind 0 bis 60 Tage, durch Komma getrennt.') }}
			</p>
			<p v-if="error" class="notice-header__error" role="alert" data-test="notice-error">
				{{ error }}
			</p>
			<NcButton
				variant="primary"
				data-test="notice-save"
				:disabled="!dirty || busy || form.body.length > maxBody"
				@click="save">
				{{ busy ? t('learning', 'Wird gespeichert…') : t('learning', 'Speichern') }}
			</NcButton>
		</template>

		<!-- Learners (and the read-only view): the text, rendered and sanitised. -->
		<template v-else-if="notice">
			<!-- eslint-disable-next-line vue/no-v-html -- markdown-it html:false + DOMPurify (materialMarkdown.js) -->
			<div v-if="bodyHtml" class="notice-header__body" data-test="notice-body-view" v-html="bodyHtml" />
			<p v-if="dueLine" class="notice-header__due" :class="{ 'notice-header__due--overdue': overdue }" data-test="notice-due">
				{{ dueLine }}
			</p>
		</template>
	</section>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { renderMaterialMarkdown } from '../utils/materialMarkdown.js'
import { formatNoticeDate, noticeDaysLeft } from '../utils/noticeView.js'
import { publishNotice, updateNotice } from '../services/noticeApi.js'
import { noticeErrorText } from '../utils/noticeErrors.js'

/**
 * Course type "notice": the top of the notice tab. Instructors edit the text (Markdown, with a
 * preview), the deadline and the reminder days, and publish the draft. Learners see the text
 * and, once the server sends it, their due date. The text is always rendered through
 * materialMarkdown.js (markdown-it without HTML, then DOMPurify), never as raw HTML.
 *
 * Prop-driven: the parent loads the notice and passes it in; a save or publish emits `updated`
 * with the server's answer.
 */
/**
 * The form fields as the server has them.
 *
 * @param {object} notice the manager view
 * @return {{body: string, deadlineDays: number, reminders: string}}
 */
function formOf(notice) {
	return {
		body: notice.body_md || '',
		deadlineDays: notice.deadline_days ?? 10,
		reminders: notice.reminder_offsets || '',
	}
}

export default {
	name: 'NoticeHeader',

	components: { NcButton },

	props: {
		courseId: {
			type: Number,
			required: true,
		},
		// the manager view (instructors) or the learner's notice (body_md, due_at)
		notice: {
			type: Object,
			default: null,
		},
		editable: {
			type: Boolean,
			default: false,
		},
		// tests: the current time in seconds
		now: {
			type: Number,
			default: null,
		},
	},

	emits: ['updated'],

	data() {
		return {
			mode: 'write',
			form: { body: '', deadlineDays: 10, reminders: '' },
			busy: false,
			error: '',
			confirmPublish: false,
		}
	},

	computed: {
		maxBody() {
			return this.notice?.max_body_length || 20000
		},
		isPublished() {
			return Boolean(this.notice?.published_at)
		},
		canPublish() {
			return (this.notice?.documents || []).length > 0
		},
		previewHtml() {
			return renderMaterialMarkdown(this.form.body)
		},
		bodyHtml() {
			const body = this.notice?.body_md
			return body ? renderMaterialMarkdown(body) : ''
		},
		dirty() {
			if (!this.notice) return false
			return this.form.body !== (this.notice.body_md || '')
				|| Number(this.form.deadlineDays) !== Number(this.notice.deadline_days)
				|| this.form.reminders.trim() !== (this.notice.reminder_offsets || '')
		},
		nowSeconds() {
			return this.now ?? Math.floor(Date.now() / 1000)
		},
		overdue() {
			const due = this.notice?.due_at
			return Boolean(due) && this.nowSeconds > due
		},
		dueLine() {
			const due = this.notice?.due_at
			if (!due) return ''
			if (this.overdue) {
				return t('learning', 'Überfällig seit {date}. Bestätigen ist weiterhin möglich.', { date: this.formatDate(due) })
			}
			// Goal-gradient: how close the due day is, in calendar days of the notice's timezone
			const date = this.formatDate(due)
			const days = noticeDaysLeft(due, this.nowSeconds, this.notice?.timezone)
			if (days === 0) {
				return t('learning', 'Bitte bis heute, {date}, bestätigen.', { date })
			}
			if (days !== null && days > 0) {
				return n('learning', 'Bitte bis {date} bestätigen (noch %n Tag).', 'Bitte bis {date} bestätigen (noch %n Tage).', days, { date })
			}
			return t('learning', 'Bitte bis {date} bestätigen.', { date })
		},
	},

	watch: {
		// The parent reloads the notice after every upload; a field the instructor is still
		// editing keeps the typed value, only untouched fields follow the server.
		notice: {
			immediate: true,
			handler(next, prev) {
				if (!next) return
				const server = formOf(next)
				if (!prev) {
					this.form = server
					return
				}
				const before = formOf(prev)
				for (const key of Object.keys(server)) {
					if (this.form[key] === before[key]) {
						this.form[key] = server[key]
					}
				}
			},
		},
	},

	methods: {
		t,

		// in the notice's timezone (both the manager view and the learner's view send it)
		formatDate(seconds) {
			return formatNoticeDate(seconds, this.notice?.timezone)
		},

		async save() {
			this.busy = true
			this.error = ''
			const changes = {}
			if (this.form.body !== (this.notice.body_md || '')) changes.body_md = this.form.body
			if (Number(this.form.deadlineDays) !== Number(this.notice.deadline_days)) changes.deadline_days = Number(this.form.deadlineDays)
			if (this.form.reminders.trim() !== (this.notice.reminder_offsets || '')) changes.reminder_offsets = this.form.reminders.trim()
			const sent = { ...this.form }
			try {
				const saved = await updateNotice(this.courseId, changes)
				// The server normalises what it stores (reminder days sorted, a blank text = none).
				// Take its spelling for every field that was saved and not typed in since, so the
				// form is not "changed" against the notice for good.
				const server = formOf(saved)
				const fields = { body_md: 'body', deadline_days: 'deadlineDays', reminder_offsets: 'reminders' }
				for (const [key, field] of Object.entries(fields)) {
					if (key in changes && this.form[field] === sent[field]) {
						this.form[field] = server[field]
					}
				}
				this.$emit('updated', saved)
			} catch (e) {
				this.error = noticeErrorText(e)
			} finally {
				this.busy = false
			}
		},

		async publish() {
			this.busy = true
			this.error = ''
			try {
				this.$emit('updated', await publishNotice(this.courseId))
				this.confirmPublish = false
			} catch (e) {
				this.error = noticeErrorText(e)
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.notice-header {
	display: flex;
	flex-direction: column;
	gap: 12px;
	margin-block-end: 20px;
}

.notice-header__draft {
	padding: 12px 16px;
	border-inline-start: 4px solid var(--color-warning);
	background: var(--color-background-hover);
	border-radius: var(--border-radius-large);
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.notice-header__draft-text,
.notice-header__published,
.notice-header__hint,
.notice-header__count {
	margin: 0;
}

.notice-header__confirm {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}

.notice-header__hint,
.notice-header__count {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.notice-header__count--over {
	color: var(--color-error-text);
}

.notice-header__editor-head {
	display: flex;
	flex-wrap: wrap;
	justify-content: space-between;
	align-items: center;
	gap: 8px;
}

.notice-header__tabs {
	display: flex;
	gap: 4px;
}

.notice-header__label {
	font-weight: 600;
}

.notice-header__textarea {
	inline-size: 100%;
	min-block-size: 10em;
	font-family: inherit;
}

.notice-header__body {
	padding: 12px 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	overflow-wrap: anywhere;
}

.notice-header__settings {
	display: flex;
	flex-wrap: wrap;
	gap: 16px;
}

.notice-header__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.notice-header__error {
	color: var(--color-error-text);
	margin: 0;
}

.notice-header__due {
	font-weight: 600;
	margin: 0;
}

.notice-header__due--overdue {
	color: var(--color-error-text);
}
</style>
