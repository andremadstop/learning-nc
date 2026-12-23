<template>
  <div class="student-dashboard">
    <div class="dashboard-header">
      <h3>{{ t('learning', 'Heute') }}</h3>
    </div>

    <div v-if="loading" class="loading-container">
      <NcLoadingIcon :size="44" />
      <p>{{ t('learning', 'Loading...') }}</p>
    </div>

    <template v-if="!loading">
      <div class="dashboard-grid">
        <!-- Left column: SmartQueue + Daily Challenge -->
        <div class="dashboard-col-left">
          <!-- SmartQueue Widget -->
          <div class="widget-card widget-smartqueue">
            <p class="section-label">{{ t('learning', 'Fällige Karten') }}</p>
            <div class="sq-widget-body">
              <span class="sq-widget-icon">&#x1F4DA;</span>
              <span class="sq-widget-count">{{ queueCount }}</span>
              <span class="sq-widget-label">{{ t('learning', 'due') }}</span>
            </div>
            <div class="sq-widget-actions">
              <button class="sq-start-btn" :disabled="queueCount === 0" @click="$emit('openSmartQueue')">
                {{ t('learning', 'Jetzt lernen') }}
              </button>
              <button v-if="remediationCount > 0" class="sq-remediation-btn" @click="$emit('openRemediation')">
                <span>&#x26A0;</span>
                {{ t('learning', 'Problemkarten') }}
                <span class="sq-rem-count">{{ remediationCount }}</span>
              </button>
            </div>
          </div>

          <!-- Maintenance Widget -->
          <div v-if="maintenanceStats && maintenanceStats.due_cards > 0" class="widget-card widget-maintenance">
            <p class="section-label">{{ t('learning', 'Wartungsmodus') }}</p>
            <div class="maintenance-body">
              <span class="maintenance-icon">&#x1F527;</span>
              <div class="maintenance-info">
                <span class="maintenance-count">{{ maintenanceStats.due_cards }}</span>
                <span class="maintenance-label">{{ t('learning', 'Karten faellig aus {n} Kursen', { n: maintenanceStats.courses }) }}</span>
              </div>
            </div>
            <p class="maintenance-estimate">~{{ maintenanceStats.estimated_minutes }} {{ t('learning', 'Min.') }}</p>
            <button class="sq-start-btn maintenance-start-btn" @click="startMaintenanceSession">
              {{ t('learning', '10 Min Wartung') }}
            </button>
          </div>

          <!-- Daily Challenge. GitHub #36: XP and challenges are gamification. -->
          <DailyChallengeCard v-if="gamificationEnabled" />
        </div>

        <!-- Right column: Streak + Daily Progress + Quick Links -->
        <div class="dashboard-col-right">
          <!-- Streak Widget (GitHub #36: gamification only) -->
          <div v-if="gamificationEnabled" class="widget-card widget-streak">
            <p class="section-label">{{ t('learning', 'Streak') }}</p>
            <div class="streak-main">
              <span class="streak-flame">&#x1F525;</span>
              <span class="streak-number">{{ streakCurrent }}</span>
              <span class="streak-unit">{{ n('learning', 'Tag', 'Tage', streakCurrent) }}</span>
              <span v-if="streakActiveToday" class="streak-active-badge">{{ t('learning', 'Heute aktiv') }}</span>
            </div>
            <div class="streak-details">
              <span class="streak-detail">{{ t('learning', 'Freeze-Token: {n}', { n: streakFreezeTokens }) }}</span>
              <span class="streak-detail">{{ n('learning', 'Längste: %n Tag', 'Längste: %n Tage', streakLongest) }}</span>
            </div>
          </div>

          <!-- Daily Progress Widget -->
          <div class="widget-card widget-progress">
            <p class="section-label">{{ t('learning', 'Tagesfortschritt') }}</p>
            <div class="progress-stats" :class="{ 'progress-stats--two': !gamificationEnabled }">
              <div class="progress-stat">
                <!-- The server reports cards reviewed today, not XP: the tile said '12 XP heute'
                     for 12 cards (audit #188). -->
                <span class="progress-value">{{ dailyCards }}</span>
                <span class="progress-label">{{ t('learning', 'cards') }} {{ t('learning', 'heute') }}</span>
              </div>
              <div class="progress-stat">
                <span class="progress-value">{{ dailySessions }}</span>
                <span class="progress-label">{{ t('learning', 'Sessions') }}</span>
              </div>
              <div v-if="gamificationEnabled" class="progress-stat">
                <span class="progress-value">{{ userLevel }}</span>
                <span class="progress-label">{{ t('learning', 'Level') }}</span>
              </div>
            </div>
          </div>

          <!-- Quick Links -->
          <div class="widget-card widget-links">
            <p class="section-label">{{ t('learning', 'Quick Links') }}</p>
            <div class="link-buttons">
              <button class="link-btn" @click="goToView('pools')">
                {{ t('learning', 'Meine Pools') }}
              </button>
              <!-- The tools open inside a course: straight there with one course to choose from,
                   otherwise the link says that a course comes first. -->
              <button v-if="offerTools" class="link-btn" data-test="tools-link" @click="openTools">
                {{ toolCourses.length === 1 ? t('learning', 'Werkzeuge') : t('learning', 'Kurs für Werkzeuge wählen') }}
              </button>
            </div>
          </div>
        </div>
      </div>

      <!-- Achievements (GitHub #101): the unlocked ones, most recent first. The activity
           "Achievement unlocked" links here (?section=achievements). Gamification only. -->
      <section
        v-if="gamificationEnabled"
        ref="achievementsSection"
        class="widget-card widget-achievements"
        aria-labelledby="dashboard-achievements-heading">
        <div class="achievements-header">
          <h4
            id="dashboard-achievements-heading"
            ref="achievementsHeading"
            class="section-label achievements-heading"
            tabindex="-1">
            {{ t('learning', 'Achievements') }}
          </h4>
          <button
            v-if="earnedBadges.length > recentBadgeLimit"
            type="button"
            class="achievements-toggle"
            aria-controls="dashboard-achievements-list"
            :aria-expanded="showAllBadges ? 'true' : 'false'"
            @click="showAllBadges = !showAllBadges">
            {{ showAllBadges
              ? t('learning', 'Weniger anzeigen')
              : t('learning', 'Alle Erfolge anzeigen ({n})', { n: earnedBadges.length }) }}
          </button>
        </div>
        <ul v-if="visibleBadges.length > 0" id="dashboard-achievements-list" class="achievements-list">
          <li
            v-for="badge in visibleBadges"
            :key="badge.badge_id"
            class="achievement-item"
            :title="badgeDescription(badge)">
            <span class="achievement-emoji" aria-hidden="true">{{ badge.emoji }}</span>
            <span class="achievement-name">{{ badgeLabel(badge) }}</span>
            <!-- Visible text: the title tooltip of a non-focusable item reaches neither keyboard
                 nor touch users, and screen readers rarely read it. -->
            <span v-if="badgeDescription(badge)" class="achievement-description">{{ badgeDescription(badge) }}</span>
            <span class="achievement-date">{{ badgeDate(badge) }}</span>
          </li>
        </ul>
        <!-- A failed user-state request is not "no achievements yet": say so instead. -->
        <p v-else-if="badgesLoadFailed" class="achievements-error" role="status">
          {{ t('learning', 'Die Erfolge konnten nicht geladen werden. Lade die Seite neu, um es noch einmal zu versuchen.') }}
        </p>
        <p v-else class="achievements-empty">
          {{ t('learning', 'Noch keine Erfolge freigeschaltet. Lern einfach weiter, der erste kommt bald.') }}
        </p>
      </section>

      <!-- Timeline Widget -->
      <div v-if="showTimeline" class="dashboard-timeline-section">
        <div class="widget-card widget-timeline">
          <div class="timeline-header">
            <p id="dashboard-timeline-label" class="section-label">{{ t('learning', 'Zeitplan') }}</p>
            <select
              v-if="enrolledCourses.length > 1"
              aria-labelledby="dashboard-timeline-label"
              v-model="selectedTimelineCourse"
              class="timeline-course-select">
              <option v-for="c in enrolledCourses" :key="c.id" :value="c.id">
                {{ c.title }}
              </option>
            </select>
            <span v-else-if="enrolledCourses.length === 1" class="timeline-course-name">
              {{ enrolledCourses[0].title }}
            </span>
          </div>
          <CourseTimeline v-if="timelineCourseId" :course-id="timelineCourseId" :exam-date="timelineExamDate" />
        </div>
      </div>

      <!-- Cheat Sheet Export -->
      <div class="dashboard-cheatsheet-section">
        <CheatSheetExport :user-name="userName" />
      </div>

      <!-- Global Feed Section -->
      <div class="dashboard-feed-section">
        <GlobalFeed />
      </div>
    </template>
  </div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import DailyChallengeCard from './DailyChallengeCard.vue'
import GlobalFeed from './GlobalFeed.vue'
import CourseTimeline from './CourseTimeline.vue'
import CheatSheetExport from './CheatSheetExport.vue'
import { RECENT_BADGE_LIMIT, earnedAtSeconds, recentEarnedBadges } from '../utils/recentBadges.js'
import { courseToolIds } from '../utils/toolCatalog.js'
import { isNoticeCourse } from '../utils/courseView.js'

/** GitHub #101: the ?section= of /dashboard that opens the achievements. */
export const ACHIEVEMENTS_SECTION = 'achievements'

export default {
  name: 'StudentDashboard',

  components: {
    NcLoadingIcon,
    DailyChallengeCard,
    GlobalFeed,
    CourseTimeline,
    CheatSheetExport,
  },

  props: {
    // Codeberg #7: an admin who switched every tool off should not be offered a tools link.
    toolsAvailable: { type: Boolean, default: true },
    // The admin's tool selection (App.vue enabledTools): with it, the link is offered only when
    // one of the learner's courses offers a tool (courseToolIds(), the rule of every other view).
    enabledTools: { type: Array, default: null },
    // GitHub #36: the admin's global gamification switch (App.vue). Off hides the daily
    // challenge, the streak and the level; due cards, the schedule and the feed stay.
    gamificationEnabled: { type: Boolean, default: true },
    // GitHub #101: the section the route names (?section=achievements); Today scrolls there and
    // moves the focus to its heading once it is loaded.
    focusSection: { type: String, default: '' },
  },
  emits: ['openCourseTools', 'openRemediation', 'openSmartQueue', 'switchView'],
  data() {
    return {
      // true from the first render: the widgets (the tools link among them) wait for the data
      loading: true,
      queueCount: 0,
      remediationCount: 0,
      maintenanceStats: null,
      enrolledCourses: [],
      // the learner's courses from GET /api/courses (enrolled, not as instructor), for the tools link
      learnerCourses: [],
      // every course the viewer can open and that is no notice (own and co-taught ones too)
      openableCourses: [],
      selectedTimelineCourse: null,
      badges: [],
      badgesLoadFailed: false,
      showAllBadges: false,
      recentBadgeLimit: RECENT_BADGE_LIMIT,
      userState: {
        streak: {
          current_streak: 0,
          longest_streak: 0,
          freeze_tokens: 0,
          is_active_today: false,
        },
        xp: { total_xp: 0, level: 1 },
        daily_progress: {
          cards_reviewed_today: 0,
          daily_goal: 20,
          sessions_today: 0,
        },
      },
    }
  },

  computed: {
    userName() {
      if (typeof OC !== 'undefined' && typeof OC.getCurrentUser === 'function') {
        const user = OC.getCurrentUser()
        return user?.displayName || user?.uid || ''
      }
      return ''
    },
    timelineCourseId() {
      if (this.selectedTimelineCourse) return this.selectedTimelineCourse
      return this.enrolledCourses.length > 0 ? this.enrolledCourses[0].id : null
    },
    timelineExamDate() {
      const course = this.enrolledCourses.find((c) => c.id === this.timelineCourseId)
      return course?.exam_date || ''
    },
    showTimeline() {
      return this.enrolledCourses.length > 0
    },
    offerTools() {
      if (!this.toolsAvailable) {
        return false
      }
      if (this.learnerCourses.length === 0) {
        return true
      }
      return this.toolCourses.length > 0
    },
    toolCourses() {
      return this.openableCourses.filter((course) => courseToolIds(course, this.enabledTools).length > 0)
    },
    streakCurrent() {
      return this.userState.streak.current_streak || 0
    },
    streakLongest() {
      return this.userState.streak.longest_streak || 0
    },
    streakFreezeTokens() {
      return this.userState.streak.freeze_tokens || 0
    },
    streakActiveToday() {
      return !!this.userState.streak.is_active_today
    },
    dailyCards() {
      return this.userState.daily_progress?.cards_reviewed_today || 0
    },
    dailySessions() {
      return this.userState.daily_progress?.sessions_today || 0
    },
    userLevel() {
      return this.userState.xp?.level || 1
    },
    earnedBadges() {
      return recentEarnedBadges(this.badges, null)
    },
    visibleBadges() {
      return this.showAllBadges ? this.earnedBadges : this.earnedBadges.slice(0, RECENT_BADGE_LIMIT)
    },
  },

  watch: {
    // An in-app link to Today while Today is open changes only the query.
    focusSection() {
      if (!this.loading) {
        this.focusRequestedSection()
      }
    },
  },

  async mounted() {
    await this.loadAll()
    this.focusRequestedSection()
  },

  methods: {
    async loadAll() {
      this.loading = true
      try {
        await Promise.all([
          this.loadQueueCount(),
          this.loadRemediationCount(),
          this.loadUserState(),
          this.loadEnrolledCourses(),
          this.loadMaintenanceStats(),
        ])
      } finally {
        this.loading = false
      }
    },

    async loadQueueCount() {
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/leitner/queue/count'))
        this.queueCount = r.data.count || 0
      } catch (e) { /* optional */ }
    },

    async loadRemediationCount() {
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/leitner/remediation/count'))
        this.remediationCount = r.data.count || 0
      } catch (e) { /* optional */ }
    },

    async loadEnrolledCourses() {
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/courses'))
        // GET /api/courses answers {own, enrolled}; the learner's courses are the enrolled ones
        const enrolled = Array.isArray(r.data?.enrolled) ? r.data.enrolled : []
        const own = Array.isArray(r.data?.own) ? r.data.own : []
        this.learnerCourses = enrolled.filter((c) => c && c.member_role !== 'instructor')
        this.openableCourses = [...own, ...enrolled].filter((c) => c && !isNoticeCourse(c))
        // a notice has no schedule
        this.enrolledCourses = this.learnerCourses.filter((c) => !isNoticeCourse(c))
      } catch (e) { /* optional */ }
    },

    async loadUserState() {
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/v1/user/state'))
        if (r.data.streak) {
          this.userState.streak = r.data.streak
        }
        if (r.data.xp) {
          this.userState.xp = r.data.xp
        }
        if (r.data.daily_progress) {
          this.userState.daily_progress = r.data.daily_progress
        }
        // GitHub #101: the badges are part of the same answer; no request of their own.
        this.badges = this.gamificationEnabled && Array.isArray(r.data.badges) ? r.data.badges : []
        this.badgesLoadFailed = false
      } catch (e) {
        // Streak, level and progress stay optional (their defaults); only the achievements
        // section says the list is missing, instead of claiming there are none yet.
        this.badgesLoadFailed = true
      }
    },

    async loadMaintenanceStats() {
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/maintenance/stats'))
        this.maintenanceStats = r.data
      } catch (e) { /* optional */ }
    },

    startMaintenanceSession() {
      this.$emit('openSmartQueue', { maintenance: true })
    },

    openTools() {
      if (this.toolCourses.length === 1) {
        this.$emit('openCourseTools', this.toolCourses[0].id)
        return
      }
      this.goToView('courses')
    },

    goToView(view) {
      this.$emit('switchView', view)
    },

    badgeLabel(badge) {
      const key = badge?.name_key || badge?.name || ''
      return key ? t('learning', key) : ''
    },

    badgeDescription(badge) {
      const key = badge?.description_key || badge?.description || ''
      return key ? t('learning', key) : ''
    },

    badgeDate(badge) {
      const seconds = earnedAtSeconds(badge?.earned_at)
      return seconds > 0 ? new Date(seconds * 1000).toLocaleDateString() : t('learning', 'Freigeschaltet')
    },

    /** GitHub #101: scroll to the section the route names and put the focus on its heading. */
    focusRequestedSection() {
      if (this.focusSection !== ACHIEVEMENTS_SECTION || !this.gamificationEnabled) {
        return
      }
      this.$nextTick(() => {
        const section = this.$refs.achievementsSection
        const heading = this.$refs.achievementsHeading
        if (!section || !heading) {
          return
        }
        const reduce = typeof window !== 'undefined' && typeof window.matchMedia === 'function'
          && window.matchMedia('(prefers-reduced-motion: reduce)').matches
        if (typeof section.scrollIntoView === 'function') {
          section.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' })
        }
        if (typeof heading.focus === 'function') {
          heading.focus({ preventScroll: true })
        }
      })
    },
  },
}
</script>

<style scoped>
.student-dashboard {
  max-width: 1200px;
  margin: 0 auto;
}

.dashboard-header {
  margin-bottom: 24px;
}

.dashboard-header h3 {
  margin: 0;
  font-size: 1.3em;
  font-weight: 700;
  color: var(--color-main-text);
}

.loading-container {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 60px 20px;
  color: var(--color-text-maxcontrast);
}

.loading-container p { margin-top: 12px; }

/* Section Labels — Data Observatory Style */
.section-label {
  font-size: 11px;
  text-transform: uppercase;
  letter-spacing: 1px;
  color: var(--color-text-maxcontrast);
  font-weight: 700;
  margin: 0 0 12px;
}

/* Grid Layout */
.dashboard-grid {
  display: grid;
  grid-template-columns: 65fr 35fr;
  gap: 20px;
  align-items: start;
}

.dashboard-col-left {
  display: flex;
  flex-direction: column;
  gap: 20px;
}

.dashboard-col-right {
  display: flex;
  flex-direction: column;
  gap: 20px;
}

/* Widget Card Base */
.widget-card {
  background: var(--color-main-background);
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large, 12px);
  padding: 20px;
  transition: transform 0.2s, box-shadow 0.2s;
}

.widget-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 4px 12px color-mix(in srgb, var(--color-main-text) 8%, transparent);
}

/* SmartQueue Widget */
.widget-smartqueue {
  border-left: 3px solid var(--color-primary-element);
}

.sq-widget-body {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 16px;
}

.sq-widget-icon { font-size: 28px; }

.sq-widget-count {
  font-size: 2.2em;
  font-weight: 700;
  color: var(--color-primary-element);
  line-height: 1;
}

.sq-widget-label {
  font-size: 14px;
  color: var(--color-text-maxcontrast);
  font-weight: 500;
}

.sq-widget-actions {
  display: flex;
  gap: 12px;
  flex-wrap: wrap;
}

.sq-start-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 12px 24px;
  border: none;
  border-radius: 12px;
  background: var(--color-primary-element);
  color: var(--color-primary-element-text);
  font-size: 15px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s;
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15);
}

/* GitHub #76: Nextcloud core gives every plain button a light primary background on :hover/:focus
   at (0,2,1), which beats the scoped rule above (0,2,0): white text on light blue. */
.sq-start-btn:hover,
.sq-start-btn:focus {
  background: var(--color-primary-element-hover);
}

.sq-start-btn:hover:not(:disabled) {
  transform: translateY(-1px);
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.2);
}

.sq-start-btn:disabled {
  opacity: 0.5;
  cursor: default;
}

.sq-remediation-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 12px 20px;
  border: 2px solid var(--color-warning);
  border-radius: 12px;
  background: color-mix(in srgb, var(--color-warning) 10%, var(--color-main-background));
  color: var(--color-warning-text);
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s;
}

.sq-remediation-btn:hover {
  background: color-mix(in srgb, var(--color-warning) 20%, var(--color-main-background));
  transform: translateY(-1px);
}

.sq-rem-count {
  padding: 2px 8px;
  border-radius: 10px;
  background: color-mix(in srgb, var(--color-warning) 20%, transparent);
  font-size: 12px;
}

/* Maintenance Widget */
.widget-maintenance {
  border-left: 3px solid var(--color-primary-element);
  background: color-mix(in srgb, var(--color-primary-element) 3%, var(--color-main-background));
}

.maintenance-body {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 8px;
}

.maintenance-icon { font-size: 28px; }

.maintenance-info {
  display: flex;
  align-items: baseline;
  gap: 8px;
}

.maintenance-count {
  font-size: 2em;
  font-weight: 700;
  color: var(--color-primary-element);
  line-height: 1;
}

.maintenance-label {
  font-size: 13px;
  color: var(--color-text-maxcontrast);
  font-weight: 500;
}

.maintenance-estimate {
  font-size: 12px;
  color: var(--color-text-maxcontrast);
  margin: 0 0 12px;
}

.maintenance-start-btn {
  background: var(--color-primary-element);
}

/* Streak Widget */
.widget-streak {
  border-left: 3px solid var(--color-warning);
}

.streak-main {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 10px;
}

.streak-flame { font-size: 28px; }

.streak-number {
  font-size: 2em;
  font-weight: 700;
  color: var(--color-warning-text);
  line-height: 1;
}

.streak-unit {
  font-size: 14px;
  color: var(--color-text-maxcontrast);
  font-weight: 500;
}

.streak-active-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 10px;
  border-radius: 12px;
  font-size: 12px;
  font-weight: 600;
  background: color-mix(in srgb, var(--color-success) 15%, transparent);
  color: var(--color-success-text);
  margin-left: auto;
}

.streak-active-badge::before {
  content: '';
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--color-success);
}

.streak-details {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.streak-detail {
  font-size: 12px;
  color: var(--color-text-maxcontrast);
}

/* Daily Progress Widget */
.widget-progress {
  border-left: 3px solid var(--color-success);
}

.progress-stats {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 12px;
  text-align: center;
}

.progress-stats--two {
  grid-template-columns: repeat(2, 1fr);
}

.progress-stat {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.progress-value {
  font-size: 1.6em;
  font-weight: 700;
  color: var(--color-main-text);
  line-height: 1.2;
}

.progress-label {
  font-size: 11px;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  color: var(--color-text-maxcontrast);
  font-weight: 500;
}

/* Quick Links */
.widget-links {
  border-left: 3px solid var(--color-primary-element);
}

.link-buttons {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.link-btn {
  display: block;
  width: 100%;
  padding: 10px 16px;
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large, 12px);
  background: var(--color-main-background);
  color: var(--color-primary-element);
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  text-align: left;
  transition: all 0.2s;
}

.link-btn:hover {
  border-color: var(--color-primary-element);
  background: color-mix(in srgb, var(--color-primary-element) 6%, var(--color-main-background));
}

/* Timeline Section */
/* Achievements (GitHub #101). Logical properties only, so Arabic mirrors. */
.widget-achievements {
  margin-top: 24px;
  border-inline-start: 3px solid var(--color-warning, #e9a700);
  scroll-margin-top: 16px;
}

.achievements-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  margin-block-end: 12px;
}

.achievements-heading {
  margin: 0;
}

.achievements-heading:focus-visible {
  outline: 2px solid var(--color-primary-element);
  outline-offset: 4px;
  border-radius: 4px;
}

.achievements-toggle {
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-pill, 20px);
  background: var(--color-main-background);
  color: var(--color-main-text);
  padding: 6px 14px;
  font-size: 13px;
  cursor: pointer;
}

.achievements-toggle:hover,
.achievements-toggle:focus-visible {
  border-color: var(--color-primary-element);
}

.achievements-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
  gap: 10px;
}

.achievement-item {
  display: grid;
  grid-template-columns: auto 1fr;
  grid-auto-rows: auto;
  column-gap: 10px;
  align-items: center;
  padding: 10px 12px;
  border-radius: var(--border-radius-large, 12px);
  background: var(--color-background-hover);
  text-align: start;
}

.achievement-emoji {
  grid-row: 1 / span 3;
  align-self: start;
  font-size: 26px;
  line-height: 1;
}

.achievement-name {
  grid-column: 2;
  font-weight: 600;
  color: var(--color-main-text);
  overflow-wrap: anywhere;
}

.achievement-description {
  grid-column: 2;
  font-size: 12px;
  color: var(--color-main-text);
  overflow-wrap: anywhere;
}

.achievement-date {
  grid-column: 2;
  font-size: 12px;
  color: var(--color-text-maxcontrast);
}

.achievements-empty {
  margin: 0;
  color: var(--color-text-maxcontrast);
}

.achievements-error {
  margin: 0;
  color: var(--color-error-text, var(--color-error));
}

.dashboard-timeline-section {
  margin-top: 24px;
  padding-top: 24px;
  border-top: 1px solid var(--color-border);
}

.widget-timeline {
  border-left: 3px solid var(--color-primary-element);
}

.timeline-header {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 4px;
}

.timeline-header .section-label {
  margin: 0;
}

.timeline-course-select {
  padding: 4px 8px;
  border: 1px solid var(--color-border-maxcontrast);
  border-radius: var(--border-radius);
  background: var(--color-main-background);
  color: var(--color-main-text);
  font-size: 0.85em;
}

.timeline-course-name {
  font-size: 0.85em;
  color: var(--color-text-maxcontrast);
}

/* Cheat Sheet Section */
.dashboard-cheatsheet-section {
  margin-top: 24px;
  padding-top: 24px;
  border-top: 1px solid var(--color-border);
}

/* Feed Section */
.dashboard-feed-section {
  margin-top: 24px;
  padding-top: 24px;
  border-top: 1px solid var(--color-border);
}

/* Responsive */
@media (max-width: 768px) {
  .dashboard-grid {
    grid-template-columns: 1fr;
  }
}
</style>
