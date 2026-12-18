<template>
	<div class="course-tab-wettbewerb">
		<div class="wettbewerb-subnav" role="tablist" @keydown="moveTablistFocus" :aria-label="t('learning', 'Wettbewerb Bereiche')">
			<button
				v-for="tab in visibleSubTabs"
				:key="tab.id"
				type="button"
				class="wettbewerb-pill"
				:class="{ active: currentSubTab === tab.id }"
				role="tab"
				:aria-selected="currentSubTab === tab.id ? 'true' : 'false'"
				@click="selectSubTab(tab.id)">
				{{ tab.label }}
			</button>
		</div>

		<!-- Leaderboard -->
		<div v-if="currentSubTab === 'leaderboard' && hasLeaderboard" class="leaderboard-section">
			<div class="section-header">
				<h4>{{ t('learning', 'Rangliste') }}</h4>
				<div class="leaderboard-header-actions">
					<label class="leaderboard-active-toggle">
						<input
							type="checkbox"
							:checked="leaderboardActiveOnly"
							@change="toggleLeaderboardActiveOnly($event.target.checked)">
						<span>{{ t('learning', 'Nur aktive ({n}T)', { n: leaderboardActiveDays }) }}</span>
					</label>
					<NcButton variant="tertiary" @click="fetchLeaderboard">
						{{ t('learning', 'Aktualisieren') }}
					</NcButton>
				</div>
			</div>

			<div v-if="leaderboardLoading" class="loading-container">
				<NcLoadingIcon :size="44" />
				<p>{{ t('learning', 'Lade Rangliste...') }}</p>
			</div>

			<div v-else-if="leaderboardData.length > 0" class="progress-table-container" role="region" :aria-label="t('learning', 'Kurs-Rangliste')">
				<table class="progress-table leaderboard-table">
					<thead>
						<tr>
							<th class="rank-col" scope="col">#</th>
							<th class="student-col sortable-col" scope="col"
								:aria-sort="leaderboardSortKey === 'user_id' ? (leaderboardSortAsc ? 'ascending' : 'descending') : undefined"
								@click="setLeaderboardSort('user_id')">
								<button type="button" class="sort-btn" @click.stop="setLeaderboardSort('user_id')">
									{{ t('learning', 'Studierende/r') }}
									<span v-if="leaderboardSortKey === 'user_id'" class="sort-arrow" aria-hidden="true">{{ leaderboardSortAsc ? '\u25B2' : '\u25BC' }}</span>
								</button>
							</th>
							<th v-if="gamificationEnabled" class="stat-col sortable-col" scope="col"
								:aria-sort="leaderboardSortKey === 'current_level' ? (leaderboardSortAsc ? 'ascending' : 'descending') : undefined"
								@click="setLeaderboardSort('current_level')">
								<button type="button" class="sort-btn" @click.stop="setLeaderboardSort('current_level')">
									{{ t('learning', 'Level') }}
									<span v-if="leaderboardSortKey === 'current_level'" class="sort-arrow" aria-hidden="true">{{ leaderboardSortAsc ? '\u25B2' : '\u25BC' }}</span>
								</button>
							</th>
							<th v-if="gamificationEnabled" class="stat-col sortable-col" scope="col"
								:aria-sort="leaderboardSortKey === 'total_xp' ? (leaderboardSortAsc ? 'ascending' : 'descending') : undefined"
								@click="setLeaderboardSort('total_xp')">
								<button type="button" class="sort-btn" @click.stop="setLeaderboardSort('total_xp')">
									{{ t('learning', 'XP') }}
									<span v-if="leaderboardSortKey === 'total_xp'" class="sort-arrow" aria-hidden="true">{{ leaderboardSortAsc ? '\u25B2' : '\u25BC' }}</span>
								</button>
							</th>
							<th class="stat-col sortable-col" scope="col"
								:aria-sort="leaderboardSortKey === 'total_mastered' ? (leaderboardSortAsc ? 'ascending' : 'descending') : undefined"
								@click="setLeaderboardSort('total_mastered')">
								<button type="button" class="sort-btn" @click.stop="setLeaderboardSort('total_mastered')">
									{{ t('learning', 'Gemeistert') }}
									<span v-if="leaderboardSortKey === 'total_mastered'" class="sort-arrow" aria-hidden="true">{{ leaderboardSortAsc ? '\u25B2' : '\u25BC' }}</span>
								</button>
							</th>
							<template v-if="isInstructor">
								<th v-if="gamificationEnabled" class="stat-col sortable-col" scope="col"
									:aria-sort="leaderboardSortKey === 'current_streak' ? (leaderboardSortAsc ? 'ascending' : 'descending') : undefined"
									@click="setLeaderboardSort('current_streak')">
									<button type="button" class="sort-btn" @click.stop="setLeaderboardSort('current_streak')">
										{{ t('learning', 'Streak') }}
										<span v-if="leaderboardSortKey === 'current_streak'" class="sort-arrow" aria-hidden="true">{{ leaderboardSortAsc ? '\u25B2' : '\u25BC' }}</span>
									</button>
								</th>
								<th class="stat-col sortable-col" scope="col"
									:aria-sort="leaderboardSortKey === 'total_sessions' ? (leaderboardSortAsc ? 'ascending' : 'descending') : undefined"
									@click="setLeaderboardSort('total_sessions')">
									<button type="button" class="sort-btn" @click.stop="setLeaderboardSort('total_sessions')">
										{{ t('learning', 'Sessions') }}
										<span v-if="leaderboardSortKey === 'total_sessions'" class="sort-arrow" aria-hidden="true">{{ leaderboardSortAsc ? '\u25B2' : '\u25BC' }}</span>
									</button>
								</th>
							</template>
						</tr>
					</thead>
					<tbody>
						<tr v-for="entry in sortedLeaderboardData" :key="entry.user_id || entry.rank"
							:class="{ 'my-row': entry.is_me || entry.user_id === myUserId, 'clickable-row': isInstructor }"
							@click="isInstructor && entry.user_id ? $emit('selectStudent', { userId: entry.user_id, courseId: courseId }) : null">
							<td class="rank-col">
								<span v-if="showMedals && entry.rank === 1" class="rank-medal">&#129351;</span>
								<span v-else-if="showMedals && entry.rank === 2" class="rank-medal">&#129352;</span>
								<span v-else-if="showMedals && entry.rank === 3" class="rank-medal">&#129353;</span>
								<span v-else>{{ entry.rank }}</span>
							</td>
							<td class="student-col">{{ entry.display_name }}</td>
							<template v-if="gamificationEnabled">
								<td class="stat-col">
									<span class="level-pill" :class="levelClass(entry.current_level)">
										Lv.{{ entry.current_level || 1 }}
									</span>
								</td>
								<td class="stat-col">{{ Number(entry.total_xp || 0).toLocaleString() }}</td>
							</template>
							<td class="stat-col">{{ entry.total_mastered || 0 }}</td>
							<template v-if="isInstructor">
								<td v-if="gamificationEnabled" class="stat-col">
									<span v-if="entry.current_streak > 0" class="streak-pill"><span v-for="i in Math.min(entry.current_streak, 3)" :key="i" class="streak-flame" :style="{ animationDelay: (i * 0.1) + 's' }">&#x1F525;</span> {{ entry.current_streak }}d</span>
									<span v-else>&mdash;</span>
								</td>
								<td class="stat-col">{{ entry.total_sessions || 0 }}</td>
							</template>
						</tr>
					</tbody>
				</table>
				<div class="progress-pagination">
					<div class="progress-pagination-meta">
						{{ t('learning', 'Zeige {start}-{end} von {total}', {
							start: leaderboardPageStart,
							end: leaderboardPageEnd,
							total: leaderboardMeta.total,
						}) }}
					</div>
					<div class="progress-pagination-actions">
						<NcButton variant="tertiary" :disabled="!canLeaderboardPagePrev || leaderboardLoading" @click="pageLeaderboardPrev">
							{{ t('learning', 'Zurück') }}
						</NcButton>
						<NcButton variant="tertiary" :disabled="!canLeaderboardPageNext || leaderboardLoading" @click="pageLeaderboardNext">
							{{ t('learning', 'Weiter') }}
						</NcButton>
					</div>
				</div>
				<p v-if="myRank !== null && !isInstructor" class="my-rank-info">
					{{ t('learning', 'Dein Rang: #{rank}', { rank: myRank }) }}
				</p>
			</div>

			<NcEmptyContent v-else
				:name="t('learning', 'Keine Ranglistendaten')">
				<template #description>
					{{ t('learning', 'Die Rangliste erscheint, sobald Studierende mit dem Lernen beginnen.') }}
				</template>
			</NcEmptyContent>
		</div>

		<!-- League -->
		<div v-if="currentSubTab === 'league'" class="league-section">
			<LeagueTab
				:courseId="courseId"
				:coursePools="coursePools"
				:isInstructor="isInstructor" />
		</div>

		<!-- Arena -->
		<div v-if="currentSubTab === 'arena'" class="arena-section">
			<ArenaSelector
				v-if="arenaSubMode === null"
				:modeConfig="course?.mode_config || {}"
				@select-mode="onArenaSelectMode" />
			<DuelMode
				v-else-if="arenaSubMode === 'duel'"
				:courseId="courseId"
				:coursePools="coursePools"
				:presetDuelCode="presetDuelCode"
				:hideJoinScreen="Boolean(presetDuelCode)"
				:contentLanguage="contentLanguage"
				@preset-consumed="$emit('preset-consumed')"
				@back="arenaSubMode = null" />
			<GameshowMode
				v-else-if="arenaSubMode === 'sprint'"
				:courseId="courseId"
				:coursePools="coursePools"
				:contentLanguage="contentLanguage"
				:mode="'sprint'"
				@back="arenaSubMode = null" />
			<GameshowMode
				v-else-if="arenaSubMode === 'elimination'"
				:courseId="courseId"
				:coursePools="coursePools"
				:contentLanguage="contentLanguage"
				:mode="'elimination'"
				@back="arenaSubMode = null" />
		</div>

		<!-- Abenteuer -->
		<div v-if="currentSubTab === 'abenteuer'" class="abenteuer-section">
			<AbenteuerMode
				:courseId="courseId"
				:coursePools="coursePools"
				:contentLanguage="contentLanguage"
				:allowedCampaigns="course && course.allowed_campaigns ? course.allowed_campaigns : null"
				@back="$emit('tab-change', 'training')" />
		</div>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { getCurrentUser } from '@nextcloud/auth'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { formatXp } from '../format.js'
import LeagueTab from './LeagueTab.vue'
import ArenaSelector from './ArenaSelector.vue'
import DuelMode from './DuelMode.vue'
import GameshowMode from './GameshowMode.vue'
import AbenteuerMode from './AbenteuerMode.vue'
import { wettbewerbTabIds } from '../utils/courseView.js'
import { moveTablistFocus } from '../utils/tablistKeydown.js'

export default {
	name: 'CourseTabWettbewerb',

	components: {
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
		LeagueTab,
		ArenaSelector,
		DuelMode,
		GameshowMode,
		AbenteuerMode,
	},

	props: {
		// GitHub #35: CourseDetail's single instructor gate (membership, student view off).
		actsAsInstructor: { type: Boolean, default: false },
		courseId: { type: Number, required: true },
		course: { type: Object, default: null },
		userRole: { type: String, required: true },
		coursePools: { type: Array, default: () => [] },
		activeTab: { type: String, default: '' },
		contentLanguage: { type: String, default: '' },
		presetDuelCode: { type: String, default: '' },
		// GitHub #36: the admin's global gamification switch; without it learners get no leaderboard.
		gamificationEnabled: { type: Boolean, default: true },
	},

	emits: ['arena-sub-mode', 'error', 'preset-consumed', 'selectStudent', 'tab-change'],
	data() {
		return {
			currentSubTab: 'leaderboard',

			// Leaderboard
			leaderboardLoading: false,
			leaderboardData: [],
			myRank: null,
			// GitHub #36: without gamification the ranking goes by mastered cards (sessions without Leitner).
			leaderboardSortKey: this.gamificationEnabled !== false
				? 'total_xp'
				: (this.course?.mode_config?.leitner === false ? 'total_sessions' : 'total_mastered'),
			leaderboardSortAsc: false,
			leaderboardPageSize: 25,
			leaderboardActiveOnly: false,
			leaderboardActiveDays: 30,
			leaderboardMeta: {
				total: 0,
				limit: 25,
				offset: 0,
			},

			// Arena sub-mode
			arenaSubMode: null,
		}
	},

	computed: {
		// GitHub #35: course membership minus the student view, computed once in CourseDetail.
		isInstructor() {
			return this.actsAsInstructor
		},
		myUserId() {
			const user = getCurrentUser()
			return user ? user.uid : null
		},
		hasLeaderboard() {
			return this.visibleSubTabs.some((tab) => tab.id === 'leaderboard')
		},
		// GitHub #36: the same list CourseDetail routes with (utils/courseView.js).
		visibleSubTabs() {
			const labels = {
				leaderboard: t('learning', 'Rangliste'),
				league: t('learning', 'Liga'),
				arena: t('learning', 'Arena'),
				abenteuer: t('learning', 'Abenteuer'),
			}
			return wettbewerbTabIds(this.course, {
				actsAsInstructor: this.isInstructor,
				gamificationEnabled: this.gamificationEnabled,
			}).map((id) => ({ id, label: labels[id] }))
		},
		sortedLeaderboardData() {
			return this.leaderboardData
		},
		// Fresh-eyes review (GitHub #36): the rank is the row's place in the current sort, so an
		// ascending sort (or one by name) handed the gold medal to whoever had the least. Medals
		// only where rank 1 means "most": a figure, sorted descending.
		showMedals() {
			return !this.leaderboardSortAsc && this.leaderboardSortKey !== 'user_id'
		},
		canLeaderboardPagePrev() {
			return (this.leaderboardMeta.offset || 0) > 0
		},
		canLeaderboardPageNext() {
			return (this.leaderboardMeta.offset + this.leaderboardMeta.limit) < this.leaderboardMeta.total
		},
		leaderboardPageStart() {
			if (this.leaderboardMeta.total === 0 || this.leaderboardData.length === 0) return 0
			return this.leaderboardMeta.offset + 1
		},
		leaderboardPageEnd() {
			if (this.leaderboardMeta.total === 0 || this.leaderboardData.length === 0) return 0
			return this.leaderboardMeta.offset + this.leaderboardData.length
		},
	},

	watch: {
		activeTab: {
			immediate: true,
			handler(tab) {
				this.syncFromActiveTab(tab)
			},
		},
		presetDuelCode: {
			immediate: true,
			handler(newCode) {
				if (newCode) {
					this.currentSubTab = 'arena'
					this.arenaSubMode = 'duel'
				}
			},
		},
		arenaSubMode(mode) {
			this.$emit('arena-sub-mode', mode)
		},
	},

	methods: {
		moveTablistFocus,
		syncFromActiveTab(tab) {
			const leafTabs = this.visibleSubTabs.map((t) => t.id)
			if (leafTabs.includes(tab)) {
				this.currentSubTab = tab
				this.lazyLoad(tab)
			} else if (!leafTabs.includes(this.currentSubTab) && leafTabs.length > 0) {
				// GitHub #36: the leaderboard default must not render when it is hidden.
				this.currentSubTab = leafTabs[0]
				this.lazyLoad(this.currentSubTab)
			}
		},
		lazyLoad(tab) {
			if (tab === 'leaderboard') {
				this.fetchLeaderboard()
			}
		},
		selectSubTab(tabId) {
			this.currentSubTab = tabId
			this.$emit('tab-change', tabId)
			if (tabId !== 'arena') {
				this.arenaSubMode = null
			}
			this.lazyLoad(tabId)
		},

		levelClass(level) {
			const l = level || 1
			if (l >= 10) return 'level-gold'
			if (l >= 5) return 'level-blue'
			return 'level-grey'
		},

		formatXp(value) {
			return formatXp(value)
		},

		onArenaSelectMode(mode) {
			this.arenaSubMode = mode
		},

		setLeaderboardSort(key) {
			if (this.leaderboardSortKey === key) {
				this.leaderboardSortAsc = !this.leaderboardSortAsc
			} else {
				this.leaderboardSortKey = key
				this.leaderboardSortAsc = key === 'user_id' || key === 'last_activity_date'
			}
			this.leaderboardMeta.offset = 0
			this.fetchLeaderboard()
		},

		toggleLeaderboardActiveOnly(checked) {
			this.leaderboardActiveOnly = !!checked
			this.leaderboardMeta.offset = 0
			this.fetchLeaderboard()
		},

		pageLeaderboardPrev() {
			if (!this.canLeaderboardPagePrev || this.leaderboardLoading) return
			this.leaderboardMeta.offset = Math.max(0, this.leaderboardMeta.offset - this.leaderboardMeta.limit)
			this.fetchLeaderboard()
		},

		pageLeaderboardNext() {
			if (!this.canLeaderboardPageNext || this.leaderboardLoading) return
			this.leaderboardMeta.offset += this.leaderboardMeta.limit
			this.fetchLeaderboard()
		},

		async fetchLeaderboard() {
			this.leaderboardLoading = true
			try {
				const url = generateUrl('/apps/learning/api/courses/{courseId}/leaderboard', { courseId: this.courseId })
				const response = await axios.get(url, {
					params: {
						limit: this.leaderboardMeta.limit || this.leaderboardPageSize,
						offset: this.leaderboardMeta.offset || 0,
						sortKey: this.leaderboardSortKey || (this.gamificationEnabled !== false ? 'total_xp' : 'total_mastered'),
						sortDir: this.leaderboardSortAsc ? 'asc' : 'desc',
						activeOnly: this.leaderboardActiveOnly ? 1 : 0,
						activeWithinDays: this.leaderboardActiveDays,
					},
				})
				this.leaderboardData = response.data.leaderboard || []
				this.myRank = response.data.my_rank
				this.leaderboardMeta = {
					total: Number(response.data?.meta?.total || this.leaderboardData.length || 0),
					limit: Number(response.data?.meta?.limit || this.leaderboardPageSize),
					offset: Number(response.data?.meta?.offset || 0),
				}
			} catch (err) {
				console.error('Failed to fetch leaderboard:', err)
				this.$emit('error', t('learning', 'Rangliste konnte nicht geladen werden.'))
			} finally {
				this.leaderboardLoading = false
			}
		},
	},
}
</script>

<style scoped>
.course-tab-wettbewerb {
	padding: 0;
}

.wettbewerb-subnav {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
	margin-bottom: 16px;
}

.wettbewerb-pill {
	padding: 6px 14px;
	border: 1px solid var(--color-border);
	border-radius: 16px;
	background: var(--color-main-background);
	color: var(--color-text-maxcontrast);
	cursor: pointer;
	font-size: 0.88em;
	font-weight: 500;
	transition: all 0.15s;
}

.wettbewerb-pill:hover {
	background: var(--color-background-hover);
	color: var(--color-main-text);
}

.wettbewerb-pill.active {
	background: color-mix(in srgb, var(--color-primary-element) 12%, transparent);
	color: var(--color-primary-element);
	border-color: var(--color-primary-element);
	font-weight: 600;
}

/* Section header */
/* phone (iPhone SE gate 2026-12-17): "Refresh" wraps below instead of being cut to "Refr…" */
.section-header {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	justify-content: space-between;
	align-items: center;
	margin-bottom: 16px;
}

.section-header h4 {
	margin: 0;
	font-size: 11px;
	text-transform: uppercase;
	letter-spacing: 1px;
	color: var(--color-text-maxcontrast);
	font-weight: 700;
}

.leaderboard-header-actions {
	display: inline-flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 12px;
}

.leaderboard-header-actions > * {
	flex-shrink: 0;
}

.leaderboard-active-toggle {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}

/* Loading */
.loading-container {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding: 60px 20px;
	color: var(--color-text-maxcontrast);
}

.loading-container p { margin-top: 12px; }

/* Progress table / leaderboard */
.progress-table-container {
	overflow-x: auto;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 12px);
}

.progress-table {
	width: 100%;
	border-collapse: collapse;
	font-size: 0.9em;
}

.progress-table th,
.progress-table td {
	padding: 10px 14px;
	text-align: center;
	border-bottom: 1px solid var(--color-border);
}

.progress-table th {
	background: var(--color-background-dark);
	font-weight: 600;
	color: var(--color-main-text);
	white-space: nowrap;
	position: sticky;
	top: 0;
}

.progress-table tbody tr:nth-child(even) {
	background: var(--color-background-hover);
}

.progress-table tbody tr:last-child td {
	border-bottom: none;
}

.progress-pagination {
	display: flex;
	justify-content: space-between;
	align-items: center;
	gap: 12px;
	padding: 10px 4px 0;
}

.progress-pagination-meta {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}

.progress-pagination-actions {
	display: inline-flex;
	gap: 8px;
}

.student-col {
	text-align: start !important;
	font-weight: 500;
	white-space: nowrap;
}

.stat-col {
	min-width: 70px;
	text-align: center;
	white-space: nowrap;
}

.rank-col {
	width: 44px;
	text-align: center !important;
	font-weight: 600;
}

.rank-medal {
	font-size: 1.4em;
}

.leaderboard-table .rank-medal { display: inline-block; }

.my-row td {
	font-weight: 700;
	background: color-mix(in srgb, var(--color-primary-element) 8%, transparent) !important;
}

.my-rank-info {
	margin-top: 12px;
	text-align: center;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}

/* Level pills */
.level-pill {
	display: inline-block;
	padding: 2px 8px;
	border-radius: 10px;
	font-size: 0.8em;
	font-weight: 700;
	white-space: nowrap;
}

.level-grey {
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}

.level-blue {
	background: color-mix(in srgb, var(--color-primary-element) 15%, transparent);
	color: var(--color-primary-element);
}

.level-gold {
	background: color-mix(in srgb, var(--color-warning) 20%, transparent);
	color: var(--color-warning-text);
}

.sortable-col {
	cursor: pointer;
	user-select: none;
}

.sortable-col:hover {
	background: color-mix(in srgb, var(--color-primary-element) 8%, var(--color-background-dark));
}

.sort-arrow {
	font-size: 0.7em;
	margin-inline-start: 4px;
}

/* GitHub #64: the header stays a column header (aria-sort); the button inside it sorts for the
   keyboard, a click anywhere on the cell still sorts for the mouse. Inline, so the cell's
   text-align places it like the label before. */
.sortable-col .sort-btn {
	display: inline-flex;
	align-items: center;
	min-height: 0;
	margin: 0;
	padding: 0;
	border: 0;
	border-radius: 0;
	background: none;
	color: inherit;
	font: inherit;
	cursor: pointer;
}

.sortable-col .sort-btn:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.clickable-row {
	cursor: pointer;
}

.clickable-row:hover td {
	background: color-mix(in srgb, var(--color-primary-element) 8%, transparent);
	transition: background 0.15s;
}

.streak-pill {
	display: inline-flex;
	align-items: center;
	gap: 1px;
	color: var(--color-warning-text);
	font-weight: 600;
}

.streak-flame {
	display: inline-block;
	animation: flame-dance 0.8s ease-in-out infinite alternate;
	font-size: 0.85em;
}

@keyframes flame-dance {
	0% { transform: translateY(0) scale(1); }
	100% { transform: translateY(-1px) scale(1.1); }
}

@media (prefers-reduced-motion: reduce) {
	.streak-flame { animation: none; }
}
</style>
