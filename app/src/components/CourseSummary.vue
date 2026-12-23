<template>
	<div class="course-summary">
		<div class="summary-header">
			<div>
				<p class="section-label">{{ t('learning', 'Kursabschluss') }}</p>
				<h3>{{ t('learning', 'Dein Kursabschluss') }}</h3>
				<p class="summary-subtitle">{{ courseName }}</p>
			</div>
			<div v-if="statsReleased" class="summary-actions">
				<NcButton
					variant="tertiary"
					:disabled="loading || !summary"
					@click="exportSummaryMarkdown">
					{{ t('learning', 'Als Markdown exportieren') }}
				</NcButton>
				<!-- GitHub #54: the snapshot is the record of a certifying course; elsewhere its
					"save certificate" label promised a certificate the course does not issue. -->
				<NcButton
					v-if="certApplicable"
					variant="primary"
					class="save-snapshot-button"
					:disabled="loading || savingSnapshot || !summary"
					@click="saveSnapshot">
					{{ savingSnapshot ? t('learning', 'Sichere...') : t('learning', 'Zeugnis sichern') }}
				</NcButton>
			</div>
		</div>

		<!-- Certification (Phase 154). GitHub #35: shown whenever the course certifies, independent of the released summary statistics below. -->
		<!-- Fresh-eyes review (GitHub #36): the green frame stood around "Noch nicht bestanden". -->
		<div v-if="zeugnisCardVisible" class="widget-card zeugnisstatus-card"
			:class="{ 'zeugnisstatus-card--passed': certApplicable && hasPassed, 'zeugnisstatus-card--renewal': certApplicable && !hasPassed && renewalOpen }">
			<p class="card-kicker">{{ t('learning', 'Zertifizierung') }}</p>
			<div v-if="!certApplicable" class="zeugnis-state">
				<span class="zeugnis-label zeugnis-na">{{ t('learning', 'Kein Zertifikat für diesen Kurs') }}</span>
			</div>
			<template v-else>
				<!-- Outcome -->
				<div class="zeugnis-state">
					<span v-if="hasPassed" class="zeugnis-label zeugnis-passed">✓ {{ t('learning', 'Bestanden') }}</span>
					<span v-else-if="renewalOpen" class="zeugnis-label zeugnis-renewal-open">{{ t('learning', 'Erneuerung offen') }}</span>
					<span v-else-if="!hasValidCertificate" class="zeugnis-label zeugnis-not-passed">{{ t('learning', 'Noch nicht bestanden') }}</span>
					<span v-if="hasPassed && passedAtFormatted" class="zeugnis-meta">{{ t('learning', 'Bestanden am') }}: {{ passedAtFormatted }}</span>
				</div>

				<!-- Certificate state. GitHub #35: an instructor of the course is never certified there (e.g. after the exam in the student view); that is no failed issuance. -->
				<NcNoteCard v-if="instructorNoCertificate" type="info" class="zeugnis-instructor">
					{{ t('learning', 'Du leitest diesen Kurs. Kursleitungen erhalten in ihrem eigenen Kurs kein Zertifikat.') }}
				</NcNoteCard>
				<NcNoteCard v-if="issuanceFailed" type="warning" class="zeugnis-issuance-error">
					{{ t('learning', 'Du hast bestanden, aber das Zertifikat konnte noch nicht ausgestellt werden. Bitte wende dich an deine Administration.') }}
				</NcNoteCard>
				<!-- GitHub #84: after a revoke the instructor can open a new cycle; then there is a way on. -->
				<NcNoteCard v-else-if="certificateRevoked" :type="newCycleOpen ? 'info' : 'error'" class="zeugnis-revoked">
					{{ newCycleOpen
						? t('learning', 'Dein Zertifikat wurde widerrufen. Deine Kursleitung hat einen neuen Zertifizierungszyklus geöffnet: Bestätige die Pflichtinhalte erneut und lege die Prüfung neu ab. Frühere Prüfungen zählen nicht mehr.')
						: t('learning', 'Dein Zertifikat wurde widerrufen. Bitte wende dich an deine Kursleitung.') }}
				</NcNoteCard>
				<div v-else-if="certificate" class="zeugnis-state zeugnis-certificate">
					<span v-if="certificate.expired" class="zeugnis-meta zeugnis-expired">
						{{ t('learning', 'Dein Zertifikat ist am {date} abgelaufen.', { date: formatTimestamp(certificate.expires_at) }) }}
					</span>
					<template v-else>
						<span class="zeugnis-label zeugnis-passed">{{ t('learning', 'Zertifikat ausgestellt') }}</span>
						<span class="zeugnis-meta">
							{{ certificate.expires_at
								? t('learning', 'Gültig bis {date}', { date: formatTimestamp(certificate.expires_at) })
								: t('learning', 'Gültig ohne Ablaufdatum') }}
						</span>
					</template>
				</div>
				<NcNoteCard v-if="newCycleOpen && !certificateRevoked" type="info" class="zeugnis-new-cycle">
					{{ newCycleText }}
				</NcNoteCard>
				<!-- GitHub #35: the first reminder opens renewal; exams from then on renew the certificate. -->
				<NcNoteCard v-if="renewalText" type="info" class="zeugnis-renewal">
					{{ renewalText }}
				</NcNoteCard>
				<p v-else-if="renewalOpensText" class="zeugnis-meta zeugnis-renewal-opens">{{ renewalOpensText }}</p>
				<NcButton
					v-if="certVerificationId"
					variant="primary"
					class="zeugnis-cert-action"
					@click="showCertModal = true">
					{{ t('learning', 'Zertifikat ansehen') }}
				</NcButton>

				<!-- What is required -->
				<div class="zeugnis-requirements">
					<p class="zeugnis-requirements-title">{{ t('learning', 'Was du für das Zertifikat brauchst') }}</p>
					<p class="zeugnis-meta">{{ t('learning', 'Bestehensgrenze: {percent} %', { percent: passStatus.threshold }) }}</p>
					<!-- Fresh-eyes C5: the exam waits for the required content; this list named only the
						exams, so a learner found the lock only on the Exam tab. -->
					<template v-if="requiresContent">
						<p class="zeugnis-meta" data-test="cert-required-content">{{ t('learning', 'Schließe zuerst alle Pflichtinhalte im Reiter „Lernmaterial“ ab. Erst dann ist die Prüfung offen.') }}</p>
						<p v-if="requiredContent" class="zeugnis-meta" data-test="cert-required-content-progress">{{ t('learning', 'Abgeschlossen: {done} von {total}', requiredContent) }}</p>
					</template>
					<template v-if="requiresPools">
						<p class="zeugnis-meta">{{ t('learning', 'Bestehe in jedem dieser Pflicht-Pools eine Prüfung im Prüfungsmodus dieses Kurses:') }}</p>
						<ul class="zeugnis-pool-list">
							<li v-for="pool in requiredPools" :key="pool.pool_id" class="zeugnis-pool" :class="{ 'zeugnis-pool--passed': pool.passed }">
								<span class="zeugnis-pool-name">{{ pool.title || t('learning', 'Pool #{id}', { id: pool.pool_id }) }}</span>
								<CertPoolResult :best-score="pool.best_score" :passed="pool.passed === true" />
							</li>
						</ul>
					</template>
					<template v-else>
						<p class="zeugnis-meta">{{ t('learning', 'Bestehe eine beliebige Prüfung im Prüfungsmodus dieses Kurses.') }}</p>
						<p class="zeugnis-meta">
							{{ passStatus.score !== null
								? t('learning', 'Bestes Ergebnis: {score} %', { score: passStatus.score })
								: t('learning', 'Noch keine Prüfung') }}
						</p>
					</template>
					<!-- GitHub #35: with required pools only their exams count — same rule as PassCriteriaService. -->
					<p v-if="requiresPools" class="zeugnis-meta zeugnis-counting-note">{{ t('learning', 'Probeprüfungen und Probedurchläufe zählen nicht für das Zertifikat. Es zählen nur Prüfungen in den Pflicht-Pools oben, die du im Prüfungsmodus mit „Prüfung starten“ beginnst.') }}</p>
					<p v-else class="zeugnis-meta zeugnis-counting-note">{{ t('learning', 'Probeprüfungen und Probedurchläufe zählen nicht für das Zertifikat. Es zählt jede Prüfung, die du im Prüfungsmodus eines Pools dieses Kurses mit „Prüfung starten“ beginnst.') }}</p>
					<p v-if="retakeText" class="zeugnis-meta">{{ retakeText }}</p>
					<p v-if="validityText" class="zeugnis-meta">{{ validityText }}</p>
				</div>
			</template>
		</div>

		<!-- GitHub #35: with the statistics unreleased, this card is the whole tab — never a blank page. -->
		<div v-if="passStatusLoading && !statsReleased" class="loading-container pass-status-loading">
			<NcLoadingIcon :size="44" />
			<p>{{ t('learning', 'Lade Kursabschluss...') }}</p>
		</div>
		<NcNoteCard v-else-if="passStatusError" type="error" class="pass-status-error">
			<p>{{ t('learning', 'Der Stand deines Zertifikats konnte nicht geladen werden.') }}</p>
			<NcButton variant="secondary" @click="fetchPassStatus">
				{{ t('learning', 'Erneut versuchen') }}
			</NcButton>
		</NcNoteCard>

		<template v-if="statsReleased">
		<div v-if="loading" class="loading-container">
			<NcLoadingIcon :size="44" />
			<p>{{ t('learning', 'Lade Kursabschluss...') }}</p>
		</div>

		<NcNoteCard v-else-if="error" type="error" class="summary-error">
			{{ error }}
		</NcNoteCard>

		<template v-else-if="summary">
			<div v-if="snapshotSaved" class="summary-toast">
				{{ t('learning', 'Snapshot gespeichert.') }}
			</div>

			<div class="summary-grid" :class="{ 'grid--single': !leitnerEnabled || !snapshotCardVisible }">
				<!-- GitHub #36: box 5 only fills with Leitner -->
				<div v-if="leitnerEnabled" class="widget-card mastery-card">
					<p class="card-kicker">{{ t('learning', 'Meisterschaft') }}</p>
					<div class="mastery-ring-shell">
						<svg class="mastery-ring" viewBox="0 0 140 140" aria-hidden="true">
							<circle class="mastery-ring-track" cx="70" cy="70" r="54" />
							<circle
								class="mastery-ring-progress"
								cx="70"
								cy="70"
								r="54"
								:stroke-dasharray="masteryCircumference"
								:stroke-dashoffset="masteryDashOffset" />
						</svg>
						<div class="mastery-ring-copy">
							<span class="mastery-rate">{{ formatPercent(mastery.mastery_rate) }}</span>
							<span class="mastery-label">{{ t('learning', 'gemeistert') }}</span>
						</div>
					</div>
					<div class="mastery-meta">
						<span>{{ formatNumber(mastery.total_mastered) }} / {{ formatNumber(mastery.total_questions) }}</span>
						<span>{{ t('learning', 'Karten in Box 5') }}</span>
					</div>
				</div>

				<div v-if="snapshotCardVisible" class="widget-card snapshot-card">
					<p class="card-kicker">{{ certApplicable ? t('learning', 'Zeugnisstatus') : t('learning', 'Schwarm') }}</p>
					<div v-if="certApplicable" class="snapshot-state">
						<strong>{{ snapshot ? t('learning', 'Snapshot vorhanden') : t('learning', 'Noch nicht gesichert') }}</strong>
						<span v-if="snapshot">{{ t('learning', 'Zuletzt gesichert: {date}', { date: formatTimestamp(snapshot.created_at) }) }}</span>
						<span v-else>{{ t('learning', 'Sichere deinen aktuellen Stand dauerhaft für später.') }}</span>
					</div>
					<div v-if="aiEnabled" class="snapshot-inline-stats">
						<div class="snapshot-inline-stat">
							<span class="snapshot-inline-value">{{ formatNumber(swarm.total_contributions) }}</span>
							<span class="snapshot-inline-label">{{ t('learning', 'Schwarm-Beiträge') }}</span>
						</div>
						<div class="snapshot-inline-stat">
							<span class="snapshot-inline-value">{{ formatNumber(swarm.approved_contributions) }}</span>
							<span class="snapshot-inline-label">{{ t('learning', 'Freigegeben') }}</span>
						</div>
					</div>
				</div>
			</div>

			<div class="stats-grid" :class="{ 'grid--single': !gamificationEnabled }">
				<!-- GitHub #36: XP, streak and duels are gamification -->
				<div v-if="gamificationEnabled" class="widget-card stat-card">
					<p class="card-kicker">{{ t('learning', 'XP & Level') }}</p>
					<div class="stat-value">{{ formatNumber(xp.total_xp) }} XP</div>
					<div class="stat-meta">{{ t('learning', 'Level {n}', { n: xp.current_level || 1 }) }}</div>
				</div>
				<div class="widget-card stat-card">
					<p class="card-kicker">{{ t('learning', 'Sessions & Genauigkeit') }}</p>
					<div class="stat-value">{{ formatNumber(sessions.total_sessions) }}</div>
					<div class="stat-meta">{{ formatPercent(sessions.overall_accuracy) }} {{ t('learning', 'Genauigkeit') }}</div>
				</div>
				<div v-if="gamificationEnabled" class="widget-card stat-card">
					<p class="card-kicker">{{ t('learning', 'Streak') }}</p>
					<div class="stat-value">{{ formatNumber(streak.current_streak) }}</div>
					<div class="stat-meta">{{ t('learning', 'Längster: {n}', { n: streak.longest_streak || 0 }) }}</div>
				</div>
				<div v-if="gamificationEnabled" class="widget-card stat-card">
					<p class="card-kicker">{{ t('learning', 'Duell-Win-Rate') }}</p>
					<div class="stat-value">{{ formatPercent(duels.win_rate) }}</div>
					<div class="stat-meta">{{ t('learning', '{wins} von {total} gewonnen', { wins: duels.wins || 0, total: duels.total_duels || 0 }) }}</div>
				</div>
			</div>

			<div class="detail-grid" :class="{ 'grid--single': !gamificationEnabled }">
				<div v-if="gamificationEnabled" class="widget-card badge-card">
					<div class="detail-header">
						<p class="card-kicker">{{ t('learning', 'Badge-Galerie') }}</p>
						<span class="detail-count">{{ earnedBadges.length }}</span>
					</div>
					<div v-if="earnedBadges.length > 0" class="badge-gallery">
						<div
							v-for="badge in earnedBadges"
							:key="badge.badge_id"
							class="badge-item"
							:title="badgeTitle(badge)">
							<span class="badge-emoji">{{ badge.emoji }}</span>
							<span class="badge-name">{{ badgeLabel(badge) }}</span>
						</div>
					</div>
					<p v-else class="empty-hint">{{ t('learning', 'Noch keine Badges in diesem Überblick sichtbar.') }}</p>
				</div>

				<div class="widget-card trouble-card">
					<div class="detail-header">
						<p class="card-kicker">{{ t('learning', 'Problemstellen') }}</p>
						<span class="detail-count">{{ troubleSpots.length }}</span>
					</div>
					<div v-if="troubleSpots.length > 0" class="trouble-list">
						<div v-for="spot in troubleSpots" :key="spot.question_id" class="trouble-row">
							<div>
								<strong>{{ t('learning', 'Frage #{id}', { id: spot.question_id }) }}</strong>
								<p>{{ t('learning', '{n} Versuche', { n: spot.attempts }) }}</p>
							</div>
							<span class="trouble-accuracy">{{ formatPercent(spot.accuracy) }}</span>
						</div>
					</div>
					<p v-else class="empty-hint">{{ t('learning', 'Keine Trouble Spots erkannt.') }}</p>
				</div>
			</div>

			<!-- Forget-Me-Not ICS Feed -->
			<div v-if="icsUrl" class="widget-card ics-card">
				<p class="card-kicker">{{ t('learning', 'Lernkalender') }}</p>
				<p class="ics-description">
					{{ t('learning', 'Abonniere deinen persoenlichen Wiederholungskalender.') }}
				</p>
				<div class="ics-actions">
					<NcButton
						variant="secondary"
						:title="t('learning', 'URL kopieren')"
						@click="copyIcsUrl">
						{{ icsCopied ? t('learning', 'Kopiert!') : t('learning', 'URL kopieren') }}
					</NcButton>
					<a
						:href="icsSubscribeUrl"
						class="ics-subscribe-link"
						target="_blank"
						rel="noopener noreferrer">
						{{ t('learning', 'Im Kalender abonnieren') }}
					</a>
				</div>
				<p class="ics-url-display">{{ icsUrl }}</p>
			</div>

			<!-- Narrative Portfolio -->
			<div class="widget-card narrative-card">
				<p class="card-kicker">{{ t('learning', 'Deine KI-Reflexion') }}</p>
				<NcLoadingIcon v-if="narrativeLoading" :size="24" />
				<template v-else-if="narrative">
					<p class="narrative-text">{{ narrative }}</p>
				</template>
				<AiConsentHint v-else-if="narrativeConsentRequired" @granted="loadNarrative" />
				<p v-else class="narrative-unavailable">
					{{ t('learning', 'KI-Reflexion nicht verfügbar. Stelle sicher, dass VirtuProf aktiviert ist.') }}
				</p>
			</div>
		</template>
		</template>

		<NcModal
			v-if="showCertModal && certVerificationId"
			size="large"
			@close="showCertModal = false">
			<div class="cert-modal-body">
				<Certificate :verification-id="certVerificationId" />
			</div>
		</NcModal>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import AiConsentHint from './AiConsentHint.vue'
import { isConsentRefusal } from '../utils/aiConsent.js'
import { generateUrl } from '@nextcloud/router'
import { getCurrentUser } from '@nextcloud/auth'
import { showError } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { getPassStatus } from '../services/CourseService.js'
import Certificate from './Certificate.vue'
import CertPoolResult from './CertPoolResult.vue'
import { exportMarkdown } from '../utils/summary-export.js'
import { isSummaryReleased } from '../utils/cert-report.js'

const MASTERY_RING_RADIUS = 54

export default {
	name: 'CourseSummary',

	components: {
		AiConsentHint,
		Certificate,
		CertPoolResult,
		NcButton,
		NcLoadingIcon,
		NcModal,
		NcNoteCard,
	},

	props: {
		courseId: {
			type: Number,
			required: true,
		},
		courseName: {
			type: String,
			default: '',
		},
		// The course (snake_case fields). Without it every section shows, as before #35.
		course: {
			type: Object,
			default: null,
		},
		// GitHub #36: the admin's global gamification switch. Off hides XP, level, streak,
		// duels and badges, also in the Markdown export. Default on = as before.
		gamificationEnabled: {
			type: Boolean,
			default: true,
		},
		// GitHub #36: the admin's AI switch (GET /api/settings/tools via CourseDetail). The swarm
		// feeds the AI assistant's knowledge; without AI its counters are left out. Unknown = off.
		aiEnabled: {
			type: Boolean,
			default: false,
		},
	},

	data() {
		return {
			loading: false,
			error: '',
			summary: null,
			snapshot: null,
			savingSnapshot: false,
			snapshotSaved: false,
			narrative: null,
			narrativeLoading: false,
			narrativeConsentRequired: false,
			icsToken: null,
			icsUrl: null,
			icsSubscribeUrl: null,
			icsLoading: false,
			icsCopied: false,
			passStatus: null,
			passStatusLoading: false,
			passStatusError: false,
			showCertModal: false,
			// Fresh-eyes C5: { done, total } of the required content, null while unknown
			requiredContent: null,
		}
	},

	computed: {
		// GitHub #36: "mastered" means cards in Leitner box 5; without Leitner it stays at 0 %.
		leitnerEnabled() {
			return this.course?.mode_config?.leitner !== false
		},
		mastery() {
			return this.summary?.mastery || {}
		},
		sessions() {
			return this.summary?.sessions || {}
		},
		xp() {
			return this.summary?.xp || {}
		},
		streak() {
			return this.summary?.streak || {}
		},
		duels() {
			return this.summary?.duels || {}
		},
		swarm() {
			return this.summary?.swarm || {}
		},
		earnedBadges() {
			return (this.summary?.badges || []).filter((badge) => badge.earned)
		},
		troubleSpots() {
			return (this.summary?.trouble_spots || []).slice(0, 5)
		},
		masteryCircumference() {
			return 2 * Math.PI * MASTERY_RING_RADIUS
		},
		masteryDashOffset() {
			const rate = Math.max(0, Math.min(100, Number(this.mastery.mastery_rate || 0)))
			return this.masteryCircumference * (1 - rate / 100)
		},
		// Show the Zeugnis card only once pass status has loaded.
		zeugnisVisible() {
			return this.passStatus !== null && !this.passStatusLoading
		},
		// GitHub #54: "no certificate for this course" only where it is the whole tab (statistics
		// not released); next to the statistics it only raised the question of a certificate.
		zeugnisCardVisible() {
			return this.zeugnisVisible && (this.certApplicable || !this.statsReleased)
		},
		// GitHub #54: the snapshot state belongs to a certifying course; the swarm figures (AI on)
		// keep the card elsewhere.
		snapshotCardVisible() {
			return this.certApplicable || this.aiEnabled
		},
		// Cert applies to this course (cert_enabled=true server-side).
		certApplicable() {
			return this.passStatus?.applicable ?? false
		},
		// Student has met the pass criteria.
		hasPassed() {
			return this.passStatus?.passed ?? false
		},
		// A certificate stays valid when the pass rule changes later; "not passed yet" above it would
		// contradict it.
		hasValidCertificate() {
			return Boolean(this.certificate) && !this.certificate.revoked && !this.certificate.expired
		},
		// Localized pass date string; null when not yet passed.
		passedAtFormatted() {
			if (!this.passStatus?.passedAt) return null
			return new Date(this.passStatus.passedAt * 1000).toLocaleDateString()
		},
		// GitHub #35: the summary statistics are released by mode_config.course_summary; the
		// certification card is not. Without a course prop everything shows (old behaviour).
		statsReleased() {
			if (!this.course) return true
			return isSummaryReleased(this.course)
		},
		certificate() {
			return this.passStatus?.certificate || null
		},
		// GitHub #84: a certification cycle an instructor opened is open ({reason, since} or null).
		newCycleOpen() {
			return !!this.passStatus?.new_cycle
		},
		// GitHub #87: a cycle opened for used-up attempts resets the attempts; earlier passes may
		// still count there (no certificate yet, or an open renewal window), so it must not claim
		// that only exams from now on count.
		newCycleText() {
			return this.passStatus?.new_cycle?.reason === 'attempts'
				? t('learning', 'Deine Kursleitung hat einen neuen Zertifizierungszyklus geöffnet. Deine Prüfungsversuche beginnen von vorn.')
				: t('learning', 'Deine Kursleitung hat einen neuen Zertifizierungszyklus geöffnet. Prüfungen ab jetzt zählen für ein neues Zertifikat.')
		},
		certificateRevoked() {
			return this.certificate?.revoked === true
		},
		// A revoked certificate is not offered; an expired one still opens (its verify page says so).
		certVerificationId() {
			if (!this.certificate || this.certificate.revoked) return null
			return this.certificate.verification_id || null
		},
		instructorNoCertificate() {
			return this.hasPassed && this.passStatus?.issuance_error === 'instructor_of_course'
		},
		issuanceFailed() {
			return this.hasPassed && !!this.passStatus?.issuance_error && !this.instructorNoCertificate
		},
		requiresPools() {
			return this.passStatus?.requirement === 'required_pools'
		},
		// the course locks its exam until the required content is done, and has some (an empty list
		// locks nothing: RequiredContentSettings says so to the instructor)
		requiresContent() {
			return this.course?.video_gate_enabled === true && this.requiredContent?.total !== 0
		},
		requiredPools() {
			return Array.isArray(this.passStatus?.pools) ? this.passStatus.pools : []
		},
		retakeText() {
			const policy = this.passStatus?.attempt_policy
			if (!policy) return ''
			if (Number(policy.cooldown_minutes) > 0) {
				return t('learning', 'Wiederholen ist erlaubt. Versuche pro Pool in diesem Kurs in 24 Stunden: höchstens {limit}. Mindestabstand zwischen zwei Versuchen (Minuten): {minutes}.', {
					limit: policy.limit_per_day,
					minutes: policy.cooldown_minutes,
				})
			}
			return t('learning', 'Wiederholen ist erlaubt. Versuche pro Pool in diesem Kurs in 24 Stunden: höchstens {limit}.', { limit: policy.limit_per_day })
		},
		// GitHub #35: renewal is open since the first reminder (server: renewal_open_since).
		renewalOpen() {
			return Number(this.passStatus?.renewal_open_since) > 0
		},
		// While still valid the new term continues from the old expiry (IssuanceService anchor);
		// after expiry (period not yet closed) it starts with the new certificate.
		renewalText() {
			if (!this.renewalOpen || this.certificateRevoked) return ''
			const open = t('learning', 'Die Erneuerung ist offen: Wenn du die Prüfung(en) jetzt bestehst, wird dein Zertifikat erneuert.')
			const cert = this.certificate
			if (cert && !cert.expired && cert.expires_at) {
				return open + ' ' + t('learning', 'Die neue Gültigkeit schließt an den {date} an.', { date: this.formatTimestamp(cert.expires_at) })
			}
			return open
		},
		renewalOpensText() {
			const opensAt = Number(this.passStatus?.renewal_opens_at)
			if (!(opensAt > 0) || this.certificateRevoked) return ''
			return t('learning', 'Die Erneuerung öffnet am {date}.', { date: this.formatTimestamp(opensAt) })
		},
		// Same precedence as IssuanceService::computeExpiry: months (when set) win over the legacy days.
		validityText() {
			if (!this.course) return ''
			const months = this.course.cert_validity_months
			if (months !== null && months !== undefined) {
				const m = Number(months)
				if (m > 0 && m % 12 === 0) {
					// GitHub #75: a validity in years is stored as whole years of months
					return t('learning', 'Gültigkeitsdauer (Jahre): {n}', { n: m / 12 })
				}
				return m > 0
					? t('learning', 'Gültigkeitsdauer (Monate): {n}', { n: m })
					: t('learning', 'Gültigkeit: unbegrenzt')
			}
			const days = Number(this.course.cert_validity_days || 0)
			return days > 0
				? t('learning', 'Gültigkeitsdauer (Tage): {n}', { n: days })
				: t('learning', 'Gültigkeit: unbegrenzt')
		},
	},

	mounted() {
		this.fetchPassStatus()
		this.fetchRequiredContent()
	},

	watch: {
		statsReleased(released) {
			if (released && !this.summary && !this.loading) {
				this.loadSummaryState()
			}
		},
		courseId: {
			immediate: true,
			handler(newId, oldId) {
				// Unreleased statistics are not loaded at all: no summary read, no AI reflection
				// call, no calendar token for a learner who only came for the certificate.
				if (this.statsReleased) {
					this.loadSummaryState()
				}
				// Initial load handled by mounted(); refetch only on actual course change.
				if (oldId !== undefined) {
					this.fetchPassStatus()
					this.fetchRequiredContent()
				}
			},
		},
	},

	methods: {
		/** Fresh-eyes C5: never throws; unknown counts leave only the sentence. */
		async fetchRequiredContent() {
			this.requiredContent = null
			if (!this.courseId || this.course?.video_gate_enabled !== true) return
			const courseId = this.courseId
			try {
				const res = await axios.get(generateUrl('/apps/learning/api/video-progress/course/{courseId}', { courseId }))
				if (courseId !== this.courseId) return
				const rows = Array.isArray(res.data?.videos) ? res.data.videos : []
				this.requiredContent = { done: rows.filter((row) => row.completed === true).length, total: rows.length }
			} catch (e) {
				this.requiredContent = null
			}
		},
		async fetchPassStatus() {
			if (!this.courseId) return
			this.passStatusLoading = true
			this.passStatusError = false
			try {
				// The pass status carries the certificate itself (GitHub #35) — no second lookup.
				this.passStatus = await getPassStatus(this.courseId)
			} catch (e) {
				console.error('fetchPassStatus failed', e)
				this.passStatus = null
				this.passStatusError = true
			} finally {
				this.passStatusLoading = false
			}
		},

		async loadNarrative() {
			this.narrativeLoading = true
			try {
				const res = await axios.post(generateUrl('/apps/learning/api/courses/{courseId}/summary/narrative', {
					courseId: this.courseId,
				}))
				this.narrative = res.data.narrative
				this.narrativeConsentRequired = isConsentRefusal(res)
			} catch (e) {
				this.narrative = null
				this.narrativeConsentRequired = isConsentRefusal(e)
			} finally {
				this.narrativeLoading = false
			}
		},

		async loadIcsToken() {
			this.icsLoading = true
			try {
				const res = await axios.post(generateUrl('/apps/learning/api/ics/generate'))
				this.icsToken = res.data.token
				this.icsUrl = res.data.url
				this.icsSubscribeUrl = res.data.url.replace(/^https?:\/\//, 'webcal://')
			} catch (e) {
				// ICS generation failed — section stays hidden, no crash
			} finally {
				this.icsLoading = false
			}
		},

		copyIcsUrl() {
			if (!this.icsUrl) return
			navigator.clipboard.writeText(this.icsUrl)
			this.icsCopied = true
			setTimeout(() => { this.icsCopied = false }, 2000)
		},

		async loadSummaryState() {
			this.loading = true
			this.error = ''
			try {
				await Promise.all([
					this.loadSummary(),
					this.loadSnapshot(),
				])
				this.loadNarrative()
				this.loadIcsToken()
			} catch (error) {
				this.error = error?.response?.data?.error || t('learning', 'Kursabschluss konnte nicht geladen werden.')
			} finally {
				this.loading = false
			}
		},

		async loadSummary() {
			const response = await axios.get(generateUrl('/apps/learning/api/courses/{courseId}/summary', {
				courseId: this.courseId,
			}))
			this.summary = response.data
		},

		async loadSnapshot() {
			try {
				const response = await axios.get(generateUrl('/apps/learning/api/courses/{courseId}/summary/snapshot', {
					courseId: this.courseId,
				}))
				this.snapshot = response.data
			} catch (error) {
				if (error?.response?.status === 404) {
					this.snapshot = null
					return
				}
				throw error
			}
		},

		async saveSnapshot() {
			this.savingSnapshot = true
			try {
				await axios.post(generateUrl('/apps/learning/api/courses/{courseId}/summary/snapshot', {
					courseId: this.courseId,
				}))
				await this.loadSnapshot()
				this.snapshotSaved = true
				setTimeout(() => {
					this.snapshotSaved = false
				}, 3000)
			} catch (error) {
				// A toast, not this.error: the error card replaces the whole summary, so a failed
				// save (rate limit, 500) would hide the data and the retry button (audit #95).
				showError(error?.response?.data?.error || t('learning', 'Snapshot konnte nicht gespeichert werden.'))
			} finally {
				this.savingSnapshot = false
			}
		},

		formatNumber(value) {
			return Number(value || 0).toLocaleString()
		},

		formatPercent(value) {
			return `${Number(value || 0).toLocaleString(undefined, {
				maximumFractionDigits: 1,
				minimumFractionDigits: Number(value || 0) % 1 === 0 ? 0 : 1,
			})}%`
		},

		// Audit #244: the export existed in utils but the button said "coming soon".
		exportSummaryMarkdown() {
			if (!this.summary) {
				return
			}
			const user = getCurrentUser()
			exportMarkdown(this.summary, this.courseName || this.course?.name || '', user?.displayName || user?.uid || '', {
				gamificationEnabled: this.gamificationEnabled,
				leitnerEnabled: this.leitnerEnabled,
				aiEnabled: this.aiEnabled,
			})
		},

		badgeLabel(badge) {
			const key = badge?.name_key || badge?.name || ''
			return key ? t('learning', key) : ''
		},

		badgeDescription(badge) {
			const key = badge?.description_key || badge?.description || ''
			return key ? t('learning', key) : ''
		},

		badgeTitle(badge) {
			return [
				this.badgeLabel(badge),
				this.badgeDescription(badge),
			].filter(Boolean).join(': ')
		},

		formatTimestamp(timestamp) {
			if (!timestamp) {
				return ''
			}
			try {
				return new Date(Number(timestamp) * 1000).toLocaleDateString(undefined, {
					year: 'numeric',
					month: 'short',
					day: 'numeric',
				})
			} catch {
				return String(timestamp)
			}
		},
	},
}
</script>

<style scoped>
.course-summary {
	display: flex;
	flex-direction: column;
	gap: 20px;
}

.summary-header {
	display: flex;
	justify-content: space-between;
	align-items: flex-start;
	gap: 16px;
}

.section-label,
.card-kicker {
	margin: 0 0 10px;
	font-size: 11px;
	font-weight: 700;
	letter-spacing: 1px;
	text-transform: uppercase;
	color: var(--color-text-maxcontrast);
}

.summary-header h3 {
	margin: 0;
	font-size: 1.45em;
	color: var(--color-main-text);
}

.summary-subtitle {
	margin: 8px 0 0;
	color: var(--color-text-maxcontrast);
}

.summary-actions {
	display: flex;
	flex-wrap: wrap;
	gap: 10px;
	justify-content: flex-end;
}

.loading-container {
	display: flex;
	flex-direction: column;
	align-items: center;
	padding: 48px 16px;
	color: var(--color-text-maxcontrast);
}

.summary-error {
	margin: 0;
}

.summary-toast {
	padding: 12px 14px;
	border-radius: 12px;
	background: var(--color-success);
	color: var(--color-success-text, var(--color-success));
	font-weight: 600;
}

.summary-grid,
.detail-grid {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 20px;
}

.stats-grid {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 16px;
}

/* GitHub #36: a grid left with one card (gamification or Leitner off) uses the full width */
.summary-grid.grid--single,
.detail-grid.grid--single,
.stats-grid.grid--single {
	grid-template-columns: minmax(0, 1fr);
}

.widget-card {
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-inline-start: 3px solid var(--color-primary-element);
	border-radius: var(--border-radius-large, 12px);
	padding: 20px;
	box-shadow: 0 4px 14px color-mix(in srgb, var(--color-main-text) 5%, transparent);
}

.mastery-card {
	display: flex;
	flex-direction: column;
	align-items: center;
	text-align: center;
}

.mastery-ring-shell {
	position: relative;
	width: 160px;
	height: 160px;
	margin-bottom: 16px;
}

.mastery-ring {
	width: 100%;
	height: 100%;
	transform: rotate(-90deg);
}

.mastery-ring-track,
.mastery-ring-progress {
	fill: none;
	stroke-width: 12;
}

.mastery-ring-track {
	stroke: color-mix(in srgb, var(--color-primary-element) 12%, var(--color-border));
}

.mastery-ring-progress {
	stroke: var(--color-primary-element);
	stroke-linecap: round;
	transition: stroke-dashoffset 0.25s ease;
}

.mastery-ring-copy {
	position: absolute;
	inset: 0;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
}

.mastery-rate,
.stat-value,
.snapshot-inline-value {
	font-size: 2em;
	font-weight: 700;
	color: var(--color-main-text);
}

.mastery-label,
.stat-meta,
.snapshot-inline-label {
	color: var(--color-text-maxcontrast);
}

.mastery-meta {
	display: flex;
	flex-direction: column;
	gap: 4px;
	color: var(--color-text-maxcontrast);
}

.snapshot-card {
	display: flex;
	flex-direction: column;
	gap: 18px;
}

/* Zeugnisstatus / Pass status (Phase 154) */
.zeugnisstatus-card {
	border-inline-start-color: var(--color-border-maxcontrast);
}

.zeugnisstatus-card--passed {
	border-inline-start-color: var(--color-element-success);
}

.zeugnisstatus-card--renewal {
	border-inline-start-color: var(--color-warning);
}

.zeugnis-state {
	display: flex;
	flex-direction: column;
	gap: 6px;
}

.zeugnis-label {
	font-size: 1.2em;
	font-weight: 700;
}

.zeugnis-passed {
	color: var(--color-success-text, var(--color-success));
}

.zeugnis-not-passed {
	color: var(--color-warning-text, var(--color-warning));
}

.zeugnis-renewal-open {
	color: var(--color-primary-element);
}

.zeugnis-na {
	color: var(--color-text-maxcontrast);
}

.zeugnis-meta {
	color: var(--color-text-maxcontrast);
}

.zeugnis-cert-action {
	margin-top: 10px;
	align-self: flex-start;
}

.zeugnis-requirements {
	margin-top: 16px;
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.zeugnis-requirements p {
	margin: 0;
}

.zeugnis-requirements-title {
	font-weight: 700;
	color: var(--color-main-text);
}

.zeugnis-pool-list {
	list-style: none;
	margin: 4px 0;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 6px;
}

.zeugnis-pool {
	display: grid;
	grid-template-columns: minmax(0, 1fr) auto auto;
	gap: 12px;
	align-items: center;
	padding: 8px 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 10px);
}

.zeugnis-pool-name {
	overflow-wrap: anywhere;
}

@media (max-width: 600px) {
	.zeugnis-pool {
		grid-template-columns: 1fr;
		gap: 2px;
	}
}

.cert-modal-body {
	padding: 24px;
}

.snapshot-state {
	display: flex;
	flex-direction: column;
	gap: 6px;
	color: var(--color-text-maxcontrast);
}

.snapshot-inline-stats {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 12px;
}

.snapshot-inline-stat {
	padding: 14px;
	border-radius: 12px;
	background: var(--color-background-hover);
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.stat-card {
	display: flex;
	flex-direction: column;
	gap: 8px;
	min-height: 150px;
}

.detail-header {
	display: flex;
	justify-content: space-between;
	align-items: center;
	gap: 12px;
	margin-bottom: 16px;
}

.detail-count {
	min-width: 28px;
	padding: 4px 10px;
	border-radius: 999px;
	background: var(--color-background-hover);
	color: var(--color-text-maxcontrast);
	font-size: 0.85em;
	font-weight: 600;
	text-align: center;
}

.badge-gallery {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(132px, 1fr));
	gap: 12px;
}

.badge-item {
	padding: 14px 12px;
	border-radius: 12px;
	background: linear-gradient(180deg, color-mix(in srgb, var(--color-warning) 12%, transparent), var(--color-background-hover));
	border: 1px solid color-mix(in srgb, var(--color-warning) 24%, var(--color-border));
	display: flex;
	flex-direction: column;
	gap: 8px;
	align-items: flex-start;
}

.badge-emoji {
	font-size: 1.8em;
	line-height: 1;
}

.badge-name {
	font-weight: 600;
	color: var(--color-main-text);
}

.trouble-list {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.trouble-row {
	display: flex;
	justify-content: space-between;
	align-items: center;
	gap: 16px;
	padding: 14px 0;
	border-top: 1px solid var(--color-border);
}

.trouble-row:first-child {
	padding-top: 0;
	border-top: 0;
}

.trouble-row p {
	margin: 6px 0 0;
	color: var(--color-text-maxcontrast);
}

.trouble-accuracy {
	color: var(--color-warning-text, var(--color-warning));
	font-weight: 700;
}

.empty-hint {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.ics-card {
	border-inline-start-color: var(--color-primary-element);
}

.ics-description {
	margin: 0 0 12px;
	color: var(--color-text-maxcontrast);
}

.ics-actions {
	display: flex;
	align-items: center;
	gap: 12px;
	flex-wrap: wrap;
	margin-bottom: 10px;
}

.ics-subscribe-link {
	color: var(--color-primary-element);
	text-decoration: none;
	font-weight: 600;
}

.ics-subscribe-link:hover {
	text-decoration: underline;
}

.ics-url-display {
	margin: 0;
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
	word-break: break-all;
	font-family: monospace;
}

.narrative-card {
	border-inline-start-color: var(--color-element-success);
}

.narrative-text {
	margin: 0;
	white-space: pre-wrap;
	line-height: 1.6;
	color: var(--color-main-text);
}

.narrative-unavailable {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-style: italic;
}

@media (max-width: 900px) {
	.summary-header {
		flex-direction: column;
	}

	.summary-actions {
		width: 100%;
		justify-content: flex-start;
	}

	.summary-grid,
	.detail-grid,
	.stats-grid,
	.snapshot-inline-stats {
		grid-template-columns: 1fr;
	}
}
</style>
