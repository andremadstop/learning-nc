<template>
	<div class="course-list">
		<div class="course-list-header">
			<h3>{{ t('learning', 'Courses') }}</h3>
			<NcButton v-if="userRole === 'instructor'"
				variant="primary"
				@click="openCreateModal">
				{{ t('learning', '+ Create Course') }}
			</NcButton>
		</div>

		<!-- Loading state -->
		<div v-if="loading" class="loading-container">
			<NcLoadingIcon :size="44" />
			<p>{{ t('learning', 'Loading courses...') }}</p>
		</div>

		<!-- Error state -->
		<NcNoteCard v-if="error" type="error" class="course-list-error">
			{{ error }}
		</NcNoteCard>

		<!-- Student welcome hint -->
		<NcNoteCard v-if="userRole === 'student' && !loading && !hintDismissed('welcome-student')" type="info" class="onboarding-hint">
			{{ t('learning', 'Welcome! Your instructor enrolls you in courses. Open a course, pick a question pool and start learning. Questions you get wrong will come back more often.') }}
			<NcButton variant="tertiary" @click="dismissHint('welcome-student')">{{ t('learning', 'Got it') }}</NcButton>
		</NcNoteCard>

		<template v-if="!loading">
			<!-- Own courses, whatever the global role: the server lets the owner manage them also after
				they left the instructor group. GitHub #35: the student view keeps them listed (opening
				one is how an instructor previews it as a learner) but without the management actions. -->
			<div v-if="ownCourses.length > 0" class="course-section own-courses">
				<h4>{{ t('learning', 'My Courses ({n})', { n: ownCourses.length }) }}</h4>
				<div class="course-grid">
					<div v-for="course in ownCourses"
						:key="'own-' + course.id"
						class="course-card"
						:data-course-id="course.id"
						@click="$emit('selectCourse', course)">
						<div class="course-card-header">
							<!-- GitHub #64: the title is the card's button; the card itself stays clickable for the mouse but holds the action menu, so it is no button itself. -->
							<button type="button" class="course-title course-card-open" @click.stop="$emit('selectCourse', course)">{{ course.title }}</button>
							<div class="course-card-actions" @click.stop>
								<span v-if="isNoticeCourse(course)" class="notice-badge" data-test="notice-badge">{{ t('learning', 'Aushang') }}</span>
								<span class="status-badge" :class="course.status">
									{{ course.status === 'active' ? t('learning', 'Active') : t('learning', 'Archived') }}
								</span>
								<NcActions v-if="!studentViewActive">
									<NcActionButton close-after-click @click.stop="editCourse(course)">
										{{ t('learning', 'Edit') }}
									</NcActionButton>
									<NcActionButton close-after-click @click.stop="toggleStatus(course)">
										{{ statusActionLabel(course) }}
									</NcActionButton>
									<NcActionButton close-after-click @click.stop="confirmDeleteCourse(course)">
										{{ t('learning', 'Delete') }}
									</NcActionButton>
								</NcActions>
							</div>
						</div>
						<p v-if="course.description" class="course-description">
							{{ truncateDescription(course.description) }}
						</p>
						<div class="course-meta">
							<span v-if="!isNoticeCourse(course)" class="meta-item">
								{{ t('learning', '{n} pools', { n: course.pool_count || 0 }) }}
							</span>
							<span class="meta-item">
								{{ t('learning', '{n} members', { n: course.member_count || 0 }) }}
								<template v-if="course.disabled_count > 0">· {{ t('learning', '{disabled} mit deaktiviertem Konto', { disabled: course.disabled_count }) }}</template>
							</span>
							<button v-if="showsCertificates(course)"
								type="button"
								class="course-certificates"
								data-test="course-certificates"
								:title="t('learning', 'Abschlussstand öffnen')"
								@click.stop="$emit('selectCourse', course, 'summary')">
								{{ t('learning', 'Zertifikat gültig: {done} von {total}', { done: course.certified_count, total: course.learner_count }) }}
							</button>
						</div>
					</div>
				</div>
			</div>

			<!-- Enrolled courses (both roles) -->
			<div v-if="enrolledCourses.length > 0" class="course-section">
				<h4>{{ t('learning', 'Enrolled Courses ({n})', { n: enrolledCourses.length }) }}</h4>
				<div class="course-grid">
					<div v-for="course in enrolledCourses"
						:key="'enrolled-' + course.id"
						class="course-card"
						@click="$emit('selectCourse', course)">
						<div class="course-card-header">
							<!-- GitHub #64: the title is the card's button; the card itself stays clickable for the mouse but holds the action menu, so it is no button itself. -->
							<button type="button" class="course-title course-card-open" @click.stop="$emit('selectCourse', course)">{{ course.title }}</button>
							<span v-if="isNoticeCourse(course)" class="notice-badge" data-test="notice-badge">{{ t('learning', 'Aushang') }}</span>
							<!-- Course type "notice": the learner's state and the next due date -->
							<span
								v-if="isNoticeCourse(course) && course.notice_state"
								class="notice-state-chip"
								:class="'notice-state-chip--' + course.notice_state"
								data-test="notice-state">{{ noticeStatusLabel(course.notice_state) }}</span>
							<span v-if="course.member_role" class="role-badge">
								{{ course.member_role }}
							</span>
						</div>
						<p v-if="course.description" class="course-description">
							{{ truncateDescription(course.description) }}
						</p>
						<div class="course-meta">
							<span v-if="course.instructor_id" class="meta-item">
								{{ t('learning', 'by {name}', { name: course.instructor_display_name || course.instructor_id }) }}
							</span>
							<span v-if="!isNoticeCourse(course)" class="meta-item">
								{{ t('learning', '{n} pools', { n: course.pool_count || 0 }) }}
							</span>
							<span v-if="isNoticeCourse(course) && course.next_due_at" class="meta-item" data-test="notice-next-due">
								{{ t('learning', 'Fällig am {date}', { date: formatNoticeDate(course.next_due_at, course.notice_timezone) }) }}
							</span>
							<button v-if="showsCertificates(course)"
								type="button"
								class="course-certificates"
								data-test="course-certificates"
								:title="t('learning', 'Abschlussstand öffnen')"
								@click.stop="$emit('selectCourse', course, 'summary')">
								{{ t('learning', 'Zertifikat gültig: {done} von {total}', { done: course.certified_count, total: course.learner_count }) }}
							</button>
						</div>
					</div>
				</div>
			</div>

			<!-- Empty state -->
			<NcEmptyContent v-if="ownCourses.length === 0 && enrolledCourses.length === 0"
				:name="emptyStateTitle">
				<template #description>
					{{ emptyStateDescription }}
				</template>
			</NcEmptyContent>
		</template>

		<!-- Create/Edit Modal -->
		<NcModal v-if="showCreateModal" @close="closeModal" @closing="closeModal">
			<div class="modal-content">
				<h3>{{ editingCourse ? t('learning', 'Edit Course') : t('learning', 'Create Course') }}</h3>

				<NcNoteCard v-if="modalError" type="error" class="modal-error">
					{{ modalError }}
				</NcNoteCard>

				<div class="form-group">
					<label for="course-title">{{ t('learning', 'Title') }} *</label>
					<NcTextField id="course-title"
						v-model="formData.title"
						:label="t('learning', 'Course title')"
						:error="!formData.title && formSubmitted"
						:disabled="saving" />
					<p v-if="!formData.title && formSubmitted" class="field-error">
						{{ t('learning', 'Title is required') }}
					</p>
				</div>

				<div class="form-group">
					<label for="course-description">{{ t('learning', 'Description') }}</label>
					<textarea id="course-description"
						v-model="formData.description"
						class="course-textarea"
						:placeholder="t('learning', 'Optional course description...')"
						:disabled="saving"
						rows="4" />
				</div>

				<!-- GitHub #67: the course profile presets the course switches once, on create. It
					is not stored; every switch stays changeable under Administration → Course rules. -->
				<fieldset v-if="!editingCourse" class="form-group course-profile" data-test="course-profile">
					<legend class="course-profile__legend">{{ t('learning', 'Kursprofil') }}</legend>
					<label v-for="option in profileOptions"
						:key="option.value"
						class="course-profile__option"
						:class="{ 'course-profile__option--selected': formData.profile === option.value }">
						<input v-model="formData.profile"
							type="radio"
							name="course-profile"
							:value="option.value"
							:disabled="saving"
							:aria-describedby="'course-profile-desc-' + option.value"
							:data-test="'course-profile-' + option.value" />
						<span class="course-profile__text">
							<span class="course-profile__title">{{ option.label }}</span>
							<span :id="'course-profile-desc-' + option.value" class="course-profile__desc">{{ option.description }}</span>
						</span>
					</label>
					<p v-if="!isNoticeProfile" class="field-hint">
						{{ t('learning', 'Das Profil ist nur eine Vorauswahl. Jeden Schalter kannst du danach unter Verwaltung → Kursregeln einzeln ändern.') }}
					</p>
					<p v-else class="field-hint" data-test="notice-profile-hint">
						{{ t('learning', 'Ein Aushang bleibt ein Aushang: Lektionen, Prüfungen und Spielmodi lassen sich später nicht einschalten.') }}
					</p>
					<!-- Notices: how many days people have to confirm; 10 is preselected. -->
					<div v-if="isNoticeProfile" class="notice-deadline" data-test="notice-deadline">
						<span id="notice-deadline-label" class="notice-deadline__label">{{ t('learning', 'Frist zum Bestätigen') }}</span>
						<div class="notice-deadline__chips" role="group" aria-labelledby="notice-deadline-label">
							<button v-for="days in deadlineChoices"
								:key="days"
								type="button"
								class="notice-deadline__chip"
								:class="{ 'notice-deadline__chip--selected': formData.deadlineDays === days }"
								:aria-pressed="formData.deadlineDays === days ? 'true' : 'false'"
								:disabled="saving"
								:data-test="'notice-deadline-' + days"
								@click="formData.deadlineDays = days">
								{{ t('learning', '{n} Tage', { n: days }) }}
							</button>
						</div>
						<label for="notice-deadline-days" class="notice-deadline__free">
							{{ t('learning', 'Andere Zahl (1–365 Tage)') }}
							<input id="notice-deadline-days"
								v-model.number="formData.deadlineDays"
								type="number"
								min="1"
								max="365"
								step="1"
								:disabled="saving"
								data-test="notice-deadline-days" />
						</label>
						<p class="field-hint" aria-live="polite" data-test="notice-deadline-preview">
							<template v-if="deadlinePreview">
								{{ t('learning', 'Fällig für heute Zugewiesene: {date}', { date: deadlinePreview }) }}
							</template>
							<template v-else>
								{{ t('learning', 'Die Frist muss zwischen 1 und 365 Tagen liegen.') }}
							</template>
						</p>
					</div>
				</fieldset>

				<div v-if="(userRole === 'instructor' || editingCourse) && !groupFieldHidden" class="form-group">
					<label for="course-group">{{ t('learning', 'Nextcloud-Gruppe') }}</label>
					<NcTextField id="course-group"
						v-model="formData.ncGroupId"
						:label="t('learning', 'Alle aktuellen Mitglieder dieser Gruppe einschreiben')"
						:disabled="saving" />
					<p class="field-hint">
						{{ t('learning', 'Optional. Beim Speichern werden alle eingeschrieben, die jetzt in dieser Gruppe sind (Gruppen-ID). Wer später dazukommt, wird nicht automatisch hinzugefügt – dafür gibt es im Kurs unter Teilnehmer die Suche nach Personen und Gruppen.') }}
					</p>
					<p v-if="groupAlreadySet" class="field-hint group-set-hint">
						{{ t('learning', 'Diese Gruppe ist schon gesetzt. Ihre Mitglieder werden nur eingeschrieben, wenn die Gruppe gesetzt oder geändert wird – erneutes Speichern schreibt niemanden ein. Wer fehlt, kannst du unter Teilnehmer hinzufügen: dort nach der Gruppe suchen.') }}
					</p>
				</div>

				<div class="modal-actions">
					<NcButton variant="tertiary"
						:disabled="saving"
						@click="closeModal">
						{{ t('learning', 'Cancel') }}
					</NcButton>
					<NcButton variant="primary"
						:disabled="saving"
						@click="saveCourse">
						<template v-if="saving">
							{{ t('learning', 'Saving...') }}
						</template>
						<template v-else>
							{{ editingCourse ? t('learning', 'Save Changes') : t('learning', 'Create') }}
						</template>
					</NcButton>
				</div>
			</div>
		</NcModal>

		<!-- Delete confirmation modal -->
		<NcModal v-if="showDeleteModal" @close="showDeleteModal = false" @closing="showDeleteModal = false" size="small">
			<div class="modal-content">
				<h3>{{ t('learning', 'Delete Course') }}</h3>
				<!-- The server refuses while certificates are valid: without the course its
					instructors could no longer withdraw one. Archiving keeps the course and is offered instead. -->
				<div v-if="deleteBlockedBy > 0" role="alert" data-test="delete-blocked">
					<p>{{ n('learning', 'Dieser Kurs kann nicht gelöscht werden: %n Zertifikat daraus ist noch gültig.', 'Dieser Kurs kann nicht gelöscht werden: %n Zertifikate daraus sind noch gültig.', deleteBlockedBy) }}</p>
					<p v-if="deletingCourse && deletingCourse.status === 'active'">{{ t('learning', 'Ohne den Kurs könnte die Kursleitung kein Zertifikat mehr widerrufen. Du kannst den Kurs stattdessen archivieren.') }}</p>
					<p v-else>{{ t('learning', 'Ohne den Kurs könnte die Kursleitung kein Zertifikat mehr widerrufen. Der Kurs ist archiviert und kann so bleiben.') }}</p>
				</div>
				<p v-else>{{ t('learning', 'Are you sure you want to delete "{title}"? This action cannot be undone.', { title: deletingCourse ? deletingCourse.title : '' }) }}</p>
				<div v-if="deleteBlockedBy > 0" class="modal-actions">
					<NcButton variant="tertiary" @click="showDeleteModal = false">
						{{ t('learning', 'Close') }}
					</NcButton>
					<NcButton v-if="deletingCourse && deletingCourse.status === 'active'"
						variant="primary"
						data-test="delete-archive-instead"
						@click="archiveInsteadOfDelete">
						{{ t('learning', 'Archive') }}
					</NcButton>
				</div>
				<div v-else class="modal-actions">
					<NcButton variant="tertiary"
						:disabled="saving"
						@click="showDeleteModal = false">
						{{ t('learning', 'Cancel') }}
					</NcButton>
					<NcButton variant="error"
						:disabled="saving"
						@click="deleteCourse">
						<template v-if="saving">
							{{ t('learning', 'Deleting...') }}
						</template>
						<template v-else>
							{{ t('learning', 'Delete') }}
						</template>
					</NcButton>
				</div>
			</div>
		</NcModal>

		<!-- GitHub #99: archiving explains itself first. "Nicht mehr anzeigen" is a user setting on
			the server (archive_confirm_skip); with it, "Archive" archives directly as before. Escape
			and "Abbrechen" archive nothing. -->
		<AccessibleDialog v-if="archivingCourse"
			:name="t('learning', 'Kurs „{title}“ archivieren?', { title: archivingCourse.title }, undefined, { escape: false, sanitize: false })"
			size="normal"
			class="archive-confirm-dialog"
			aria-describedby="archive-confirm-text"
			data-test="archive-confirm"
			@closing="cancelArchive">
			<!-- The dialog announces this text with its name. The checkbox sits with the buttons, so the
				first focus lands on the text (AccessibleDialog falls back to its content) and not on a
				box that Space would tick before the explanation was heard. -->
			<div id="archive-confirm-text">
				<CourseArchiveExplanation :can-reactivate="true" :has-exam-date="!!archivingCourse.exam_date" :is-notice="isNoticeCourse(archivingCourse)" />
			</div>
			<template #actions>
				<NcCheckboxRadioSwitch :model-value="archiveDontShowAgain"
					class="archive-confirm__skip"
					data-test="archive-confirm-skip"
					@update:model-value="archiveDontShowAgain = $event">
					{{ t('learning', 'Nicht mehr anzeigen') }}
				</NcCheckboxRadioSwitch>
				<NcButton variant="tertiary"
					:disabled="archiving"
					data-test="archive-confirm-cancel"
					@click="cancelArchive">
					{{ t('learning', 'Abbrechen') }}
				</NcButton>
				<NcButton variant="primary"
					:disabled="archiving"
					data-test="archive-confirm-ok"
					@click="confirmArchive">
					{{ t('learning', 'Archivieren') }}
				</NcButton>
			</template>
		</AccessibleDialog>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import AccessibleDialog from './AccessibleDialog.vue'
import CourseArchiveExplanation from './CourseArchiveExplanation.vue'
import { showSuccess, showError } from '@nextcloud/dialogs'
import hintMixin from '../hintMixin.js'
import { isNoticeCourse, noticeDuePreview, NOTICE_DEADLINE_CHOICES, NOTICE_DEFAULT_DEADLINE_DAYS } from '../utils/courseView.js'
import { formatNoticeDate, noticeStatusLabel } from '../utils/noticeView.js'

export default {
	name: 'CourseList',

	components: {
		NcButton,
		NcEmptyContent,
		NcModal,
		NcTextField,
		NcActions,
		NcActionButton,
		NcLoadingIcon,
		NcNoteCard,
		NcCheckboxRadioSwitch,
		AccessibleDialog,
		CourseArchiveExplanation,
	},

	mixins: [hintMixin],

	props: {
		userRole: {
			type: String,
			required: true,
			validator(value) {
				return ['instructor', 'student'].includes(value)
			},
		},
		// GitHub #35: an instructor previewing the app as a student (userRole is then 'student').
		studentViewActive: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['selectCourse'],
	data() {
		return {
			loading: false,
			saving: false,
			error: '',
			modalError: '',
			ownCourses: [],
			enrolledCourses: [],
			showCreateModal: false,
			showDeleteModal: false,
			editingCourse: null,
			deletingCourse: null,
			// valid certificates that keep the course from being deleted (server answer 409)
			deleteBlockedBy: 0,
			// GitHub #99: the archive confirmation
			archivingCourse: null,
			archiveDontShowAgain: false,
			archiving: false,
			// null = not read from the server yet; read on the first "Archive"
			archiveConfirmSkip: null,
			formSubmitted: false,
			formData: {
				title: '',
				description: '',
				ncGroupId: '',
				profile: 'it',
				deadlineDays: NOTICE_DEFAULT_DEADLINE_DAYS,
			},
			deadlineChoices: NOTICE_DEADLINE_CHOICES,
		}
	},

	computed: {
		emptyStateTitle() {
			if (this.userRole === 'instructor') {
				return t('learning', 'No courses yet')
			}
			return t('learning', 'No enrolled courses')
		},
		emptyStateDescription() {
			if (this.userRole === 'instructor') {
				return t('learning', 'Create your first course to get started.')
			}
			return t('learning', 'You are not enrolled in any courses yet. Your instructor will add you to a course — check back soon!')
		},
		// GitHub #67: the two course profiles offered when a course is created.
		profileOptions() {
			return [
				{
					value: 'it',
					label: t('learning', 'IT-Prüfungsvorbereitung'),
					description: t('learning', 'Die bisherigen Standardwerte: Training, Leitner, Prüfung, Simulator-Werkzeuge, Klassenbuch und Lernpartner sind eingeschaltet.'),
				},
				{
					value: 'mandatory',
					label: t('learning', 'Pflichtschulung mit Zertifikat'),
					description: t('learning', 'Training, Prüfung und Zertifizierung sind eingeschaltet. Leitner, Simulator-Werkzeuge, Klassenbuch, Lernpartner, Spielmodi und „Zu LinkedIn hinzufügen“ sind aus.'),
				},
				{
					value: 'notice',
					label: t('learning', 'Aushang'),
					description: t('learning', 'Dokumente lesen und bestätigen, ohne Lektionen und Prüfung. Jede Person hat eine Frist zum Bestätigen.'),
				},
			]
		},
		isNoticeProfile() {
			return !this.editingCourse && this.formData.profile === 'notice'
		},
		// A notice has no course group: its people are assigned to the notice itself.
		groupFieldHidden() {
			return this.isNoticeProfile || (this.editingCourse !== null && isNoticeCourse(this.editingCourse))
		},
		// The due date of someone assigned today, or '' for a deadline outside 1..365.
		deadlinePreview() {
			const due = noticeDuePreview(this.formData.deadlineDays)
			return due ? due.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' }) : ''
		},
		/**
		 * GitHub #35: courses can carry a group from before the field enrolled anyone (it used to
		 * restrict self-enrolment only), or from a save whose enrolment failed. Saving it again
		 * enrols nobody, so the form says so instead of implying it happened.
		 */
		groupAlreadySet() {
			const current = (this.editingCourse?.nc_group_id || '').trim()
			return current !== '' && this.formData.ncGroupId.trim() === current
		},
	},

	mounted() {
		this.fetchCourses()
	},

	methods: {
		// The server sends the figures only for certifying courses the reader teaches. The student
		// view has no page behind them.
		showsCertificates(course) {
			return !this.studentViewActive && Number(course.learner_count) > 0
		},
		isNoticeCourse,
		noticeStatusLabel,
		formatNoticeDate,

		/** A notice is closed by archiving it; its menu says so, "Archive" alone was not found. */
		statusActionLabel(course) {
			if (course.status !== 'active') {
				return t('learning', 'Activate')
			}
			return isNoticeCourse(course) ? t('learning', 'Abschließen (archivieren)') : t('learning', 'Archive')
		},

		async fetchCourses() {
			this.loading = true
			this.error = ''
			try {
				const url = generateUrl('/apps/learning/api/courses')
				const response = await axios.get(url)
				this.ownCourses = response.data.own || []
				this.enrolledCourses = response.data.enrolled || []
			} catch (err) {
				console.error('Failed to fetch courses:', err)
				this.error = t('learning', 'Failed to load courses. Please try again.')
			} finally {
				this.loading = false
			}
		},

		truncateDescription(text) {
			if (!text) {
				return ''
			}
			const maxLength = 120
			if (text.length <= maxLength) {
				return text
			}
			return text.substring(0, maxLength) + '...'
		},

		openCreateModal() {
			this.editingCourse = null
			this.formData = { title: '', description: '', ncGroupId: '', profile: 'it', deadlineDays: NOTICE_DEFAULT_DEADLINE_DAYS }
			this.formSubmitted = false
			this.modalError = ''
			this.showCreateModal = true
		},

		editCourse(course) {
			this.editingCourse = course
			this.formData = {
				title: course.title || '',
				description: course.description || '',
				ncGroupId: course.nc_group_id || '',
				profile: 'it',
				deadlineDays: NOTICE_DEFAULT_DEADLINE_DAYS,
			}
			this.formSubmitted = false
			this.modalError = ''
			this.showCreateModal = true
		},

		closeModal() {
			// Keep close behavior robust across nc-vue modal event variants
			// and avoid stale form state when reopening quickly.
			this.showCreateModal = false
			this.editingCourse = null
			this.formSubmitted = false
			this.modalError = ''
			this.formData = { title: '', description: '', ncGroupId: '', profile: 'it', deadlineDays: NOTICE_DEFAULT_DEADLINE_DAYS }
		},

		async saveCourse() {
			this.formSubmitted = true
			if (!this.formData.title.trim()) {
				return
			}
			if (this.isNoticeProfile && !noticeDuePreview(this.formData.deadlineDays)) {
				this.modalError = t('learning', 'Die Frist muss zwischen 1 und 365 Tagen liegen.')
				return
			}

			this.saving = true
			this.modalError = ''

			try {
				const payload = {
					title: this.formData.title.trim(),
				}
				// On edit the description is always sent: an omitted field keeps the old text on the
				// server, so an emptied description was never saved (audit #94).
				const description = this.formData.description.trim()
				if (description || this.editingCourse) {
					payload.description = description
				}
				// GitHub #35: on edit the group is always sent ('' removes it); the server enrols
				// the group's current members when the group is new or changed.
				const groupId = this.groupFieldHidden ? '' : this.formData.ncGroupId.trim()
				if (groupId || (this.editingCourse && !this.groupFieldHidden)) {
					payload.ncGroupId = groupId
				}
				// GitHub #67: only a new course gets a profile; the IT profile is the server default.
				if (!this.editingCourse && this.formData.profile === 'mandatory') {
					payload.profile = 'mandatory'
				}

				let data
				if (this.editingCourse) {
					const url = generateUrl('/apps/learning/api/courses/{id}', { id: this.editingCourse.id })
					data = (await axios.put(url, payload)).data
					showSuccess(t('learning', 'Course updated'))
				} else {
					// A notice: the profile becomes the course type for good, with its deadline.
					// Set here, in the create branch only (the update never carries either).
					if (this.isNoticeProfile) {
						payload.profile = 'notice'
						payload.deadlineDays = this.formData.deadlineDays
					}
					const url = generateUrl('/apps/learning/api/courses')
					data = (await axios.post(url, payload)).data
					showSuccess(t('learning', 'Course created'))
				}
				this.reportGroupEnrollment(data?.enrollment)

				this.closeModal()
				await this.fetchCourses()
			} catch (err) {
				console.error('Failed to save course:', err)
				const code = err.response?.data?.code
				if (code === 'group_unavailable') {
					this.modalError = t('learning', 'Die Gruppe „{group}“ gibt es nicht oder du darfst sie nach den Freigabe-Einstellungen nicht verwenden. Der Kurs wurde nicht gespeichert.', { group: this.formData.ncGroupId.trim() })
				} else if (code === 'invalid_deadline') {
					this.modalError = t('learning', 'Die Frist muss zwischen 1 und 365 Tagen liegen.')
				} else if (code === 'too_many') {
					this.modalError = t('learning', 'Die Gruppe „{group}“ hat mehr als {max} Mitglieder, so viele können nicht in einem Schritt eingeschrieben werden. Der Kurs wurde nicht gespeichert.', { group: this.formData.ncGroupId.trim(), max: err.response.data.max })
				} else {
					const message = err.response?.data?.error || err.response?.data?.message
					this.modalError = message || t('learning', 'Failed to save course. Please try again.')
				}
			} finally {
				this.saving = false
			}
		},

		reportGroupEnrollment(enrollment) {
			if (!enrollment) {
				return
			}
			if (enrollment.error) {
				showError(t('learning', 'Der Kurs wurde gespeichert, aber die Mitglieder der Gruppe „{group}“ konnten nicht (vollständig) eingeschrieben werden. Prüfe die Liste unter Teilnehmer.', { group: enrollment.group_id }))
				return
			}
			showSuccess(t('learning', 'Gruppe „{group}“ eingeschrieben – neu: {added}, schon im Kurs: {already}.', {
				group: enrollment.group_id,
				added: enrollment.added,
				already: enrollment.already,
			}))
		},

		async toggleStatus(course) {
			// GitHub #99: "Archive" explains first, unless the person chose "Nicht mehr anzeigen".
			// "Activate" needs no explanation and stays one click.
			if (course.status === 'active' && !(await this.isArchiveConfirmSkipped())) {
				this.archiveDontShowAgain = false
				this.archivingCourse = course
				return
			}
			await this.setCourseStatus(course, course.status === 'active' ? 'archived' : 'active')
		},

		/** A failed read shows the dialog: explaining once too often beats archiving unexplained. */
		async isArchiveConfirmSkipped() {
			if (this.archiveConfirmSkip === null) {
				try {
					const res = await axios.get(generateUrl('/apps/learning/api/settings/personal'))
					this.archiveConfirmSkip = res.data?.archive_confirm_skip === 'yes'
				} catch (err) {
					console.error('Failed to read the archive confirmation setting:', err)
					return false
				}
			}
			return this.archiveConfirmSkip
		},

		async confirmArchive() {
			const course = this.archivingCourse
			if (!course || this.archiving) {
				return
			}
			this.archiving = true
			try {
				if (this.archiveDontShowAgain) {
					// Archiving does not depend on it: a failed save only means the dialog comes back.
					try {
						await axios.put(generateUrl('/apps/learning/api/settings/personal/archive-confirm'), { skip: true })
						this.archiveConfirmSkip = true
					} catch (err) {
						console.error('Failed to save the archive confirmation setting:', err)
					}
				}
				this.archivingCourse = null
				await this.setCourseStatus(course, 'archived')
			} finally {
				this.archiving = false
				this.focusCourseCard(course)
			}
		},

		cancelArchive() {
			const course = this.archivingCourse
			if (!course || this.archiving) {
				return
			}
			this.archivingCourse = null
			this.focusCourseCard(course)
		},

		/** Focus back to the course the dialog was about (its action menu is gone with the dialog). */
		focusCourseCard(course) {
			this.$nextTick(() => {
				const button = this.$el?.querySelector?.(`[data-course-id="${Number(course.id)}"] .course-card-open`)
				button?.focus?.()
			})
		},

		async setCourseStatus(course, newStatus) {
			try {
				const url = generateUrl('/apps/learning/api/courses/{id}', { id: course.id })
				await axios.put(url, { status: newStatus })
				showSuccess(t('learning', newStatus === 'active' ? 'Course activated' : 'Course archived'))
				await this.fetchCourses()
			} catch (err) {
				console.error('Failed to update course status:', err)
				this.error = t('learning', 'Failed to update course status.')
			}
		},

		confirmDeleteCourse(course) {
			this.deletingCourse = course
			this.deleteBlockedBy = 0
			this.showDeleteModal = true
		},

		async archiveInsteadOfDelete() {
			const course = this.deletingCourse
			this.showDeleteModal = false
			this.deletingCourse = null
			await this.toggleStatus(course)
		},

		async deleteCourse() {
			if (!this.deletingCourse) {
				return
			}

			this.saving = true
			try {
				const url = generateUrl('/apps/learning/api/courses/{id}', { id: this.deletingCourse.id })
				await axios.delete(url)
				showSuccess(t('learning', 'Course deleted'))
				this.showDeleteModal = false
				this.deletingCourse = null
				await this.fetchCourses()
			} catch (err) {
				if (err?.response?.status === 409 && err.response.data?.error === 'valid_certificates') {
					this.deleteBlockedBy = Number(err.response.data.certificates) || 1
					return
				}
				console.error('Failed to delete course:', err)
				this.error = t('learning', 'Failed to delete course.')
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style>
/* GitHub #99: the dialog is teleported, so this cannot be scoped. Checkbox and two buttons do not
   fit next to each other on a phone; they wrap instead of running out of the dialog. */
.archive-confirm-dialog .dialog__actions {
	flex-wrap: wrap;
}
</style>

<style scoped>
/* GitHub #99: left of the buttons; wraps above them on a narrow screen */
.archive-confirm__skip {
	margin-inline-end: auto;
}

.course-list {
	padding: 20px;
	max-width: 1200px;
	margin: 0 auto;
}

.course-list-header {
	display: flex;
	justify-content: space-between;
	align-items: center;
	margin-bottom: 24px;
}

.course-list-header h3 {
	margin: 0;
	font-size: 1.4em;
	font-weight: 700;
	color: var(--color-main-text);
}

.course-list-error {
	margin-bottom: 16px;
}

.loading-container {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding: 60px 20px;
	color: var(--color-text-maxcontrast);
}

.loading-container p { margin-top: 12px; }

.course-section {
	margin-bottom: 32px;
}

.course-section h4 {
	font-size: 11px;
	text-transform: uppercase;
	letter-spacing: 1px;
	color: var(--color-text-maxcontrast);
	font-weight: 700;
	margin: 0 0 14px 0;
}

.course-grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
	gap: 16px;
}

.course-card {
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
	padding: 20px;
	cursor: pointer;
	transition: transform 0.2s, box-shadow 0.2s, border-color 0.2s;
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.course-card:hover {
	transform: translateY(-2px);
	box-shadow: 0 4px 12px color-mix(in srgb, var(--color-main-text) 8%, transparent);
	border-color: var(--color-primary-element);
}

/* The badges wrap below the title when they do not fit next to it. The title keeps the width of its
   longest word (min-width: auto; no word-break, it would allow a break after any letter); only a
   word longer than the whole card is broken. */
.course-card-header {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-start;
	gap: 8px;
}

.course-title {
	font-size: 1.1em;
	font-weight: 600;
	color: var(--color-main-text);
	overflow-wrap: break-word;
	flex: 1 1 8em;
	max-width: 100%;
}

/* GitHub #64: the title button looks like the title it replaced; while it has the focus the whole card is outlined too. */
.course-card-open {
	min-height: 0;
	margin: 0;
	padding: 0;
	border: 0;
	border-radius: 0;
	background: none;
	font: inherit;
	font-size: 1.1em;
	font-weight: 600;
	text-align: start;
	cursor: pointer;
}

/* The general touch target size (#app-learning button in style.css) replaced min-width: auto, and
   the title shrank below its longest word and broke inside it. */
.course-card .course-card-header .course-card-open {
	min-width: auto !important;
	overflow: visible;
}

/* GitHub #79: Nextcloud's core rule for buttons (button:not(.button-vue):hover/:focus) paints a
   background that beats the rule above and showed as a square block on the title. The whole card
   reacts to the pointer already, so the title gets no hover background of its own. */
.course-card-open:hover,
.course-card-open:focus,
.course-card-open:active {
	background: none;
}

.course-card:has(.course-card-open:focus-visible) {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.course-card-actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px;
	max-width: 100%;
}

.status-badge {
	display: inline-block;
	padding: 2px 10px;
	border-radius: 12px;
	font-size: 0.75em;
	font-weight: 600;
	text-transform: uppercase;
	letter-spacing: 0.03em;
	white-space: nowrap;
}

.status-badge.active {
	background: var(--color-success);
	color: var(--color-success-text, var(--color-success));
}

.status-badge.archived {
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}

.role-badge {
	display: inline-block;
	padding: 2px 10px;
	border-radius: 12px;
	font-size: 0.75em;
	font-weight: 600;
	text-transform: capitalize;
	background: color-mix(in srgb, var(--color-primary-element) 15%, transparent);
	color: var(--color-primary-element);
	white-space: nowrap;
}

.course-description {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
	margin: 0;
	line-height: 1.4;
	word-break: break-word;
}

.course-meta {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 16px;
	margin-top: auto;
	padding-top: 8px;
	border-top: 1px solid var(--color-border);
}

.meta-item {
	font-size: 11px;
	font-weight: 500;
	color: var(--color-text-maxcontrast);
	letter-spacing: 0.3px;
}

/* the way to who is still missing, right from the card */
.course-card .course-certificates {
	min-height: 32px;
	margin: 0;
	padding: 4px 12px;
	border: 1px solid var(--color-primary-element);
	border-radius: var(--border-radius-pill, 999px);
	background: transparent;
	color: var(--color-primary-element);
	font-size: 12px;
	font-weight: 600;
	cursor: pointer;
}

.course-card .course-certificates:hover {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

/* Modal styles */
.modal-content {
	padding: 24px;
	min-width: 320px;
}

.modal-content h3 {
	margin: 0 0 20px 0;
	font-size: 1.2em;
	font-weight: 700;
	color: var(--color-main-text);
}

.modal-error {
	margin-bottom: 16px;
}

.form-group {
	margin-bottom: 16px;
}

.form-group label {
	display: block;
	font-weight: 600;
	margin-bottom: 6px;
	font-size: 0.9em;
	color: var(--color-main-text);
}

.course-textarea {
	width: 100%;
	padding: 10px 12px;
	border: 2px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
	resize: vertical;
	font-family: inherit;
	font-size: 0.95em;
	color: var(--color-main-text);
	background: var(--color-main-background);
	box-sizing: border-box;
}

.course-textarea:focus {
	border-color: var(--color-primary-element);
	outline: none;
}

.course-textarea:disabled {
	opacity: 0.6;
	cursor: not-allowed;
}

.field-error {
	color: var(--color-error-text);
	font-size: 0.8em;
	margin: 4px 0 0 0;
}

.field-hint {
	color: var(--color-text-maxcontrast);
	font-size: 0.8em;
	margin: 4px 0 0 0;
}

/* GitHub #67: course profile choice (create only). Logical properties keep RTL right. */
.course-profile {
	border: none;
	padding: 0;
	margin-inline: 0;
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.course-profile__legend {
	font-weight: 600;
	margin-bottom: 6px;
	padding: 0;
	font-size: 0.9em;
	color: var(--color-main-text);
}

.form-group .course-profile__option {
	display: flex;
	align-items: flex-start;
	gap: 10px;
	margin: 0;
	padding: 10px 12px;
	border: 2px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
	font-weight: normal;
	cursor: pointer;
	background: var(--color-main-background);
}

.form-group .course-profile__option--selected {
	border-color: var(--color-primary-element);
}

.course-profile__option input {
	margin-block-start: 3px;
	flex-shrink: 0;
}

.course-profile__text {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.course-profile__title {
	font-weight: 600;
	color: var(--color-main-text);
}

.course-profile__desc {
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
}

/* Notices: deadline chips and the free field. Logical properties keep RTL right. */
.notice-deadline {
	display: flex;
	flex-direction: column;
	gap: 6px;
	margin-block-start: 8px;
	padding-block: 8px;
	padding-inline: 12px;
	border-inline-start: 3px solid var(--color-primary-element);
}

.notice-deadline__label {
	font-weight: bold;
}

.notice-deadline__chips {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
}

.notice-deadline__chip {
	min-height: 34px;
	padding-inline: 12px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-pill, 17px);
	background: var(--color-main-background);
	color: var(--color-main-text);
	cursor: pointer;
}

.notice-deadline__chip--selected {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element-light);
	font-weight: bold;
}

.notice-deadline__free {
	display: flex;
	align-items: center;
	gap: 8px;
}

.notice-deadline__free input {
	inline-size: 6em;
}

.notice-state-chip {
	border: 1px solid transparent;
	padding-block: 2px;
	padding-inline: 8px;
	border-radius: var(--border-radius-pill);
	font-size: 0.85em;
	font-weight: 600;
	background: var(--color-background-dark);
}

.notice-state-chip--overdue {
	background: var(--color-main-background);
	border: 1px solid var(--color-error);
	color: var(--color-error-text);
}

.notice-state-chip--confirmed {
	background: var(--color-main-background);
	border: 1px solid var(--color-success);
	color: var(--color-success-text);
}

.notice-badge {
	padding-block: 2px;
	padding-inline: 8px;
	border-radius: var(--border-radius-pill, 10px);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text, var(--color-main-text));
	font-size: 0.8em;
	font-weight: bold;
}

.modal-actions {
	display: flex;
	justify-content: flex-end;
	gap: 8px;
	margin-top: 24px;
	padding-top: 16px;
	border-top: 1px solid var(--color-border);
}

/* Responsive adjustments */
@media (max-width: 768px) {
	.course-list {
		padding: 12px;
	}

	.course-grid {
		grid-template-columns: 1fr;
	}

	.course-list-header {
		flex-direction: column;
		align-items: flex-start;
		gap: 12px;
	}

	.modal-content {
		padding: 16px;
		min-width: unset;
	}
}

@media (prefers-reduced-motion: reduce) {
	.course-card:hover { transform: none; }
}

.onboarding-hint {
	margin-bottom: 16px;
}
</style>
