<template>
	<section ref="root" class="training-privacy" aria-labelledby="training-privacy-heading">
		<!-- GitHub #75: no comment beside <section>. The bundle keeps template comments, so one there
			makes the root a fragment, $el no element, and the IntersectionObserver threw on every course page. -->
		<div class="training-privacy__top">
			<h4 id="training-privacy-heading" class="training-privacy__heading">
				<span class="training-privacy__icon" aria-hidden="true">🔒</span>
				{{ notice ? t('learning', 'Datenschutzhinweis zu diesem Aushang') : t('learning', 'Datenschutzhinweis zur Pflichtschulung') }}
			</h4>
			<!-- GitHub #75: after the first view a short line; the details on request. -->
			<button
				v-if="collapsible"
				type="button"
				class="training-privacy__toggle"
				data-test="training-privacy-toggle"
				:aria-expanded="expanded ? 'true' : 'false'"
				aria-controls="training-privacy-details"
				@click="toggle">
				{{ expanded ? t('learning', 'Details ausblenden') : t('learning', 'Details anzeigen') }}
			</button>
		</div>

		<!-- Course type "notice": what a notice stores about the person (MANUAL 4.1), no video sentence -->
		<dl v-if="notice" v-show="expanded" id="training-privacy-details" class="training-privacy__list" data-test="training-privacy-notice">
			<div class="training-privacy__row">
				<dt>{{ t('learning', 'Welche Daten') }}</dt>
				<dd>{{ t('learning', 'Gespeichert werden, seit wann und bis wann dir dieser Aushang zugewiesen ist (direkt oder über eine Gruppe, und warum die Zuweisung endete), dein Name, wie er bei der Zuweisung angezeigt wurde, je Dokument und Fassung deine Frist, wann du es geöffnet und wann du es bestätigt hast, und wann eine Erinnerung an dich verschickt wurde und ob sie zugestellt wurde.') }}</dd>
			</div>
			<div class="training-privacy__row">
				<dt>{{ t('learning', 'Wer es sieht') }}</dt>
				<dd>{{ t('learning', 'Die Lehrkräfte dieses Aushangs und die Administration sehen im Bericht, ob und wann du bestätigt hast, und können den Bericht exportieren. Ein Öffnen zeigt nur, dass du das Dokument geöffnet hast, nicht dass du es gelesen hast.') }}</dd>
			</div>
			<div class="training-privacy__row" data-test="training-privacy-retention">
				<dt>{{ t('learning', 'Wie lange') }}</dt>
				<dd>{{ t('learning', 'Zuweisung, Fristen und Erinnerungen werden gelöscht, wenn nach dem Ende deiner Zuweisung die Aufbewahrungsfrist abgelaufen ist, spätestens mit deinem Konto. Wann du ein Dokument geöffnet hast, wird nach Ablauf der Aufbewahrungsfrist gelöscht. Deine Bestätigungen bleiben als Nachweis, bis dein Konto gelöscht wird. Im Prüfprotokoll bleibt danach nur ein Pseudonym.') }}</dd>
			</div>
			<div class="training-privacy__row">
				<dt>{{ t('learning', 'Zweck') }}</dt>
				<dd>{{ t('learning', 'Nachweis, dass du die Dokumente dieses Aushangs zur Kenntnis genommen hast. Es werden nur die dafür nötigen Daten verarbeitet. Eine Kopie deiner Daten erhältst du über „Meine Daten exportieren“ in deinen persönlichen Learning-Einstellungen.') }}</dd>
			</div>
		</dl>
		<dl v-else v-show="expanded" id="training-privacy-details" class="training-privacy__list">
			<div class="training-privacy__row">
				<dt>{{ t('learning', 'Welche Daten') }}</dt>
				<dd v-if="documentOpens" data-test="training-privacy-data-opens">
					{{ t('learning', 'Gespeichert werden dein Abschlussstatus, der Zeitpunkt des Abschlusses und wann du welches Pflichtdokument zuletzt geöffnet hast.') }}
				</dd>
				<dd v-else>{{ t('learning', 'Gespeichert werden ausschließlich dein Abschlussstatus und der Zeitpunkt des Abschlusses.') }}</dd>
			</div>
			<!-- GitHub #86: the open of a required document is recorded in this course -->
			<div v-if="documentOpens" class="training-privacy__row" data-test="training-privacy-opens">
				<dt>{{ t('learning', 'Geöffnete Pflichtdokumente') }}</dt>
				<dd>{{ t('learning', 'Wenn du ein Pflichtdokument öffnest, wird gespeichert, welche Fassung du wann zuletzt geöffnet hast. Erst danach kannst du es als gelesen bestätigen. Das zeigt nur, dass du es geöffnet hast, nicht dass du es gelesen hast. Die Angabe wird im Kurs niemandem angezeigt und nach Ablauf der Aufbewahrungsfrist gelöscht, spätestens mit deinem Konto.') }}</dd>
			</div>
			<div class="training-privacy__row">
				<dt>{{ t('learning', 'Zweck & Rechtsgrundlage') }}</dt>
				<dd>{{ t('learning', 'Nachweis der Pflichtschulung zur Erfüllung einer rechtlichen Verpflichtung (Art. 6 Abs. 1 lit. c DSGVO). Es werden nur die dafür erforderlichen Daten verarbeitet (Datenminimierung, Art. 5 Abs. 1 lit. c DSGVO).') }}</dd>
			</div>
			<div class="training-privacy__row">
				<dt>{{ t('learning', 'Kein Tracking') }}</dt>
				<dd class="training-privacy__emphasis">{{ t('learning', 'Wiedergabemuster (welche Sekunden, wie oft) werden NICHT dauerhaft gespeichert.') }}</dd>
			</div>
		</dl>

		<div v-if="showAcknowledge" class="training-privacy__actions">
			<button
				type="button"
				class="training-privacy__ack"
				@click="acknowledge">
				{{ acknowledgeLabel || t('learning', 'Verstanden') }}
			</button>
		</div>
	</section>
</template>

<script>
/**
 * DSGVO Art.13 TRAINING-START transparency notice (DSGVO-04).
 * This is a SEPARATE surface from the third-party embed consent
 * (VideoConsentOverlay): it is shown at the start of a Pflichtschulung course
 * and states, in plain language, which data is processed, on which legal
 * basis, and — mirroring the VIDEO-06 transient-segment design — that detailed
 * playback patterns are NOT permanently stored.
 */
import { getCurrentUser } from '@nextcloud/auth'

/**
 * GitHub #75: per account in this browser; without storage the notice stays expanded.
 * GitHub #86 (review): the notice that names the opens of required documents has its own key.
 * Whoever saw the shorter notice before gets the longer one expanded once (Art. 13: a new kind
 * of data is shown, not hidden behind "Show details"). The base key stays as it was, so courses
 * without the option fold exactly as before.
 */
function seenKey(documentOpens, notice = false) {
	return 'learning:training-privacy-seen:' + (getCurrentUser()?.uid || '') + (notice ? ':notice' : (documentOpens ? ':opens' : ''))
}

function readSeen(documentOpens, notice = false) {
	try {
		return window.localStorage.getItem(seenKey(documentOpens, notice)) === '1'
	} catch (e) {
		return false
	}
}

function writeSeen(documentOpens, notice = false) {
	try {
		if (notice) {
			// a notice's text is a notice's own: it folds only after it was seen itself
			window.localStorage.setItem(seenKey(false, true), '1')
			return
		}
		window.localStorage.setItem(seenKey(false), '1')
		if (documentOpens) {
			// The longer notice contains the shorter one.
			window.localStorage.setItem(seenKey(true), '1')
		}
	} catch (e) {
		// private window, blocked storage: shown in full next time
	}
}

export default {
	name: 'TrainingPrivacyNotice',

	props: {
		// GitHub #75: shown in full the first time, then folded to its heading with "Show details".
		collapsible: {
			type: Boolean,
			default: false,
		},
		// When true, render a "Verstanden" button emitting `acknowledged`.
		showAcknowledge: {
			type: Boolean,
			default: false,
		},
		acknowledgeLabel: {
			type: String,
			default: '',
		},
		// GitHub #86: the course records when a learner opens a required document
		documentOpens: {
			type: Boolean,
			default: false,
		},
		// Course type "notice": its own heading and data list (assignment periods, deadlines,
		// reminders, opens, confirmations and how long each is kept), its own "seen" key
		notice: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['acknowledged'],

	data() {
		const seen = this.collapsible && readSeen(this.documentOpens, this.notice)
		return { expanded: !seen }
	},

	watch: {
		// GitHub #86 (review): the course switched the option on while the notice was shown
		// (course data reloaded): the opens are new to a learner who only saw the shorter notice.
		documentOpens(value) {
			if (value && !this.notice && this.collapsible && !this.expanded && !readSeen(true)) {
				this.expanded = true
				this.observe()
			}
		},
	},

	mounted() {
		this.observe()
	},

	beforeUnmount() {
		this.observer?.disconnect()
		this.observer = null
	},

	methods: {
		observe() {
			// GitHub #75 (review): "seen" only once it was on screen. Learners find the notice last,
			// below the materials; marking it on mount folded it for good, in every course, for
			// someone who never scrolled down to it. Without IntersectionObserver it stays expanded.
			if (this.observer || !this.collapsible || !this.expanded || typeof window.IntersectionObserver !== 'function') {
				return
			}
			this.observer = new window.IntersectionObserver((entries) => {
				if (entries.some((entry) => entry.isIntersecting && entry.intersectionRatio >= 0.5)) {
					this.markSeen()
				}
			}, { threshold: 0.5 })
			this.observer.observe(this.$refs.root)
		},

		markSeen() {
			if (this.collapsible) {
				writeSeen(this.documentOpens, this.notice)
			}
			this.observer?.disconnect()
			this.observer = null
		},

		toggle() {
			this.expanded = !this.expanded
			this.markSeen()
		},

		acknowledge() {
			this.markSeen()
			this.$emit('acknowledged')
		},
	},
}
</script>

<style scoped>
.training-privacy {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 16px 20px;
	border: 1px solid var(--color-border);
	border-inline-start: 4px solid var(--color-primary-element);
	border-radius: var(--border-radius-large, 12px);
	background: color-mix(in srgb, var(--color-primary-element) 5%, var(--color-main-background));
}

.training-privacy__heading {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 0;
	font-size: 1em;
	font-weight: 700;
	color: var(--color-main-text);
}

.training-privacy__top {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 8px 16px;
}

.training-privacy__toggle {
	min-height: 36px;
	padding: 0 12px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-main-background);
	color: var(--color-main-text);
	cursor: pointer;
}

.training-privacy__toggle:hover,
.training-privacy__toggle:focus {
	background: var(--color-background-hover);
	color: var(--color-main-text);
}

.training-privacy__toggle:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.training-privacy__list {
	margin: 0;
	display: flex;
	flex-direction: column;
	gap: 10px;
}

.training-privacy__row {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.training-privacy__row dt {
	font-size: 0.78em;
	font-weight: 700;
	text-transform: uppercase;
	letter-spacing: 0.04em;
	color: var(--color-text-maxcontrast);
}

.training-privacy__row dd {
	margin: 0;
	font-size: 0.9em;
	line-height: 1.5;
	color: var(--color-main-text);
}

.training-privacy__emphasis {
	font-weight: 600;
}

.training-privacy__actions {
	margin-top: 4px;
}

.training-privacy__ack {
	min-height: 44px;
	padding: 0 18px;
	border: 1px solid var(--color-border-dark);
	border-radius: 8px;
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	font-weight: 600;
	cursor: pointer;
}

/* GitHub #76: Nextcloud core gives every plain button a light primary background on :hover/:focus
   at (0,2,1), which beats the scoped rule above (0,2,0): white text on light blue. */
.training-privacy__ack:hover,
.training-privacy__ack:focus {
	background: var(--color-primary-element-hover);
}

.training-privacy__ack:focus-visible {
	outline: 3px solid var(--color-primary-element);
	outline-offset: 2px;
}
</style>
