<template>
  <div class="leitner-mode">
    <div v-if="!initialized && !initError" class="leitner-init">
      <h3>{{ t('learning', 'Smart Repetition') }}</h3>
      <p>{{ t('learning', 'Initialize this pool for adaptive spaced repetition learning') }}</p>
      <NcNoteCard v-if="!hintDismissed('leitner-init')" type="info" class="onboarding-hint">
        {{ t('learning', 'Cards adapt to your pace. After each reveal, rate whether a card felt hard or easy. Difficult cards return sooner, easy cards later.') }}
        <NcButton variant="tertiary" @click="dismissHint('leitner-init')">{{ t('learning', 'Got it') }}</NcButton>
      </NcNoteCard>
      <div class="init-actions">
        <NcButton variant="primary" @click="initialize" :disabled="initializing">{{ initializing ? t('learning', 'Initializing...') : t('learning', 'Initialize Leitner System') }}</NcButton>
        <NcButton variant="tertiary" @click="$emit('back')">{{ t('learning', 'Back') }}</NcButton>
      </div>
    </div>

    <div v-else-if="initError" class="leitner-init">
      <NcNoteCard type="error">{{ initError }}</NcNoteCard>
      <div class="init-actions">
        <NcButton variant="primary" @click="checkInitialized">{{ t('learning', 'Retry') }}</NcButton>
        <NcButton variant="tertiary" @click="$emit('back')">{{ t('learning', 'Back') }}</NcButton>
      </div>
    </div>

    <div v-else-if="!started" class="leitner-dashboard">
      <NcNoteCard v-if="stats.due_count > 0" type="info" class="due-banner">
        <strong>{{ t('learning', '{n} questions due for review', { n: stats.due_count }) }}</strong>
        <NcButton variant="primary" @click="startReview" class="due-start-btn">
          {{ t('learning', 'Start Review') }}
        </NcButton>
      </NcNoteCard>
      <NcNoteCard v-else type="success" class="due-banner">
        <strong>{{ t('learning', 'All caught up!') }}</strong><br/><small>{{ t('learning', 'No questions due for review right now') }}</small>
      </NcNoteCard>

      <div class="stats-row">
        <div class="stat-card"><div class="stat-value">{{ stats.total }}</div><div class="stat-label">{{ t('learning', 'Total Cards') }}</div></div>
        <div class="stat-card"><div class="stat-value">{{ stats.accuracy }}%</div><div class="stat-label">{{ t('learning', 'Accuracy') }}</div></div>
        <div class="stat-card"><div class="stat-value">{{ stats.mastery_percentage }}%</div><div class="stat-label">{{ t('learning', 'Mastered') }}</div></div>
        <div class="stat-card"><div class="stat-value">{{ stats.total_answered }}</div><div class="stat-label">{{ t('learning', 'Reviews Done') }}</div></div>
        <div v-if="streak.current_streak > 0" class="stat-card streak-card" :title="n('learning', 'Längste: %n Tag', 'Längste: %n Tage', Number(streak.longest_streak) || 0)"><div class="stat-value streak-value">{{ streak.current_streak }}</div><div class="stat-label"><span class="streak-flames"><span v-for="i in Math.min(streak.current_streak, 5)" :key="i" class="streak-flame" :style="{ animationDelay: (i * 0.12) + 's' }">&#x1F525;</span></span> {{ t('learning', 'Day Streak') }}</div></div>
      </div>

      <h4 class="section-title">{{ t('learning', 'Review Buckets') }}</h4>
      <div class="box-grid">
        <div v-for="i in 5" :key="i" class="box-card" :class="['box-' + i]">
          <div class="box-header">
            <div class="box-number">Box {{ i }}</div>
            <div class="box-count">{{ stats['box_' + i] || 0 }}</div>
          </div>
          <div class="box-label">{{ boxLabels[i] }}</div>
          <NcProgressBar :value="boxPercentage(i)" size="small" />
        </div>
      </div>

      <div class="mastery-section">
        <div class="mastery-header"><span>{{ t('learning', 'Overall Progress') }}</span><span class="mastery-pct">{{ stats.mastery_percentage }}%</span></div>
        <NcProgressBar :value="stats.mastery_percentage" />
      </div>

      <div class="action-buttons">
        <NcButton variant="tertiary" @click="$emit('back')">{{ t('learning', 'Back to Pool') }}</NcButton>
      </div>
    </div>

    <div v-else-if="!showResults" ref="review" class="leitner-review">
      <div class="review-header">
        <div class="review-counter">{{ t('learning', 'Question {n} of {total}', { n: currentIndex + 1, total: dueQuestions.length }) }}</div>
        <NcProgressBar :value="reviewProgress" />
      </div>
      <div v-if="currentItem" class="review-card">
        <QuestionLanguageSwitcher v-model="questionLanguage" :question="currentItem" />
        <div class="review-box-indicator">{{ reviewBoxIndicator }}</div>
        <!-- #66: intro before answering, then the voice of the chosen option and the dialog after
             it — first in the card, one player, one place (Andre 18.11.: "Mini-Slideshow"). -->
        <QuestionMediaPlayer :question-id="currentItem.question_id || currentItem.id"
                             :answered="answered"
                             :reveal="questionMedia"
                             :content-language="effectiveContentLanguage"
                             :answer-correct="answered ? !!lastAnswer : null"
                             :selected-answer-ids="mediaSelectedIds"
                             @conceal="questionConcealed = $event" />
        <QuestionConceal :conceal="questionConcealed" :question-key="currentItem.question_id || currentItem.id">
          <QuestionScenario :question="currentItem" />
          <QuestionText tag="div" class="question-text" :text="currentItem.text" />
          <div v-if="leitnerMetaHint" class="leitner-meta-hint">{{ leitnerMetaHint }}</div>
          <div v-if="fsrsIntervalNoticeVisible && fsrsIntervalNotice" class="fsrs-interval-notice">
            {{ fsrsIntervalNotice }}
          </div>
          <div v-if="fsrsStabilityVisible" class="fsrs-stability">
            <div class="fsrs-stability__header">
              <span class="fsrs-stability__label">{{ t('learning', 'Stability') }}</span>
              <strong class="fsrs-stability__value">{{ fsrsStabilityLabel }}</strong>
            </div>
            <div class="fsrs-stability__track">
              <div class="fsrs-stability__fill" :style="{ width: fsrsStabilityPercent + '%' }"></div>
            </div>
          </div>
          <div v-if="isCurrentMulti" class="multi-hint">{{ t('learning', 'Select all correct answers') }}</div>
          <!-- #66: the hint, only while the card is still open -->
          <QuestionHint v-if="!answered" :question="currentItem" />

          <!-- PBQ block -->
          <div v-if="!answered && isPbq" class="pbq-answer-area">
            <PbqRenderer
              :question="currentItem"
              :disabled="submitting"
              @submit="submitPbqAnswer"
              @skip="nextQuestion"
            />
          </div>
          <div v-else-if="answered && isPbq" class="answer-feedback">
            <NcNoteCard :type="lastAnswer ? 'success' : 'error'">
              {{ lastAnswer ? t('learning', 'Correct!') : t('learning', 'Incorrect') }}
              — {{ pbqPoints }}/{{ pbqMaxPoints }} {{ t('learning', 'points') }}
            </NcNoteCard>
            <NcNoteCard v-if="currentItem.explanation" type="info">
              <strong>{{ t('learning', 'Explanation:') }}</strong> <QuestionText class="question-explanation" :text="currentItem.explanation" />
            </NcNoteCard>
            <RichFeedbackPanel :rich="richFeedback" />
            <NcNoteCard v-if="currentItem.note_visible && currentItem.instructor_note" type="info">
              <strong>{{ t('learning', 'Note:') }}</strong> {{ currentItem.instructor_note }}
            </NcNoteCard>
            <div v-if="awaitingFsrsRating" class="fsrs-rating-panel">
              <div class="fsrs-rating-title">{{ fsrsPromptText }}</div>
              <div class="fsrs-rating-buttons" role="radiogroup" :aria-label="t('learning', 'Review confidence')">
                <button
                  v-for="option in fsrsRatingOptions"
                  :key="option.id"
                  class="fsrs-btn"
                  :class="'fsrs-btn--' + option.tone"
                  :disabled="submitting"
                  :aria-keyshortcuts="option.keyHint"
                  :aria-label="fsrsOptionAriaLabel(option)"
                  @click="rateCard(option.rating)">
                  <span class="fsrs-btn-top">
                    <span class="fsrs-key">{{ option.keyHint }}</span>
                    <span class="fsrs-label">{{ option.label }}</span>
                  </span>
                  <span v-if="fsrsDetailedStats" class="fsrs-btn-meta">{{ option.intervalLabel }}</span>
                </button>
              </div>
            </div>
            <NcButton v-else variant="primary" wide @click="nextQuestion" class="next-btn">
              {{ currentIndex < dueQuestions.length - 1 ? t('learning', 'Next Question \u2192') : t('learning', 'See Results') }}
            </NcButton>
          </div>

          <div v-else-if="!answered && isOpenQuestion" class="open-answer-area">
            <textarea v-model="openAnswer" :placeholder="t('learning', 'Type your answer...')" rows="3" class="nc-input open-textarea" :disabled="submitting"></textarea>
            <NcButton variant="primary" @click="submitOpenAnswer" :disabled="submitting || !openAnswer.trim()">
              {{ t('learning', 'Submit Answer') }}
            </NcButton>
          </div>
          <div v-else-if="!answered" class="answer-options">
            <template v-if="isCurrentMulti">
              <button
                v-for="answer in currentItem.answers"
                :key="answer.id"
                @click="toggleMultiAnswer(answer.id)"
                class="answer-btn"
                :class="{ 'answer-selected': selectedAnswerIds.includes(answer.id) }"
                :disabled="submitting"
              >{{ answer.text }}</button>
              <div class="multi-submit-area">
                <NcButton variant="primary" @click="submitMultiAnswer" :disabled="submitting || selectedAnswerIds.length === 0">
                  {{ t('learning', 'Submit Answer') }}
                </NcButton>
              </div>
            </template>
            <template v-else>
              <button v-for="answer in currentItem.answers" :key="answer.id" @click="submitAnswer(answer)" class="answer-btn" :disabled="submitting">{{ answer.text }}</button>
            </template>
          </div>
          <div v-else-if="answered && isOpenQuestion" class="answer-feedback">
            <NcNoteCard :type="lastAnswer ? 'success' : 'error'">{{ lastAnswer ? t('learning', 'Correct!') : t('learning', 'Incorrect') }}</NcNoteCard>
            <div class="open-answer-review">
              <div class="open-review-row"><strong>{{ t('learning', 'Your answer') }}:</strong> {{ lastOpenAnswer }}</div>
              <div class="open-review-row"><strong>{{ t('learning', 'Model answer') }}:</strong> {{ displayCorrectAnswerTexts.length > 0 ? displayCorrectAnswerTexts[0] : '' }}</div>
            </div>
            <NcNoteCard v-if="currentItem.explanation" type="info"><QuestionText class="question-explanation" :text="currentItem.explanation" /></NcNoteCard>
            <RichFeedbackPanel :rich="richFeedback"
                               :answers="isOpenQuestion ? [] : (currentItem.answers || [])"
                               :selected-ids="isCurrentMulti ? lastSelectedAnswerIds : (lastSelectedAnswerId !== null ? [lastSelectedAnswerId] : [])" />
            <NcNoteCard v-if="currentItem.note_visible && currentItem.instructor_note" type="info">
              <strong>{{ t('learning', 'Note:') }}</strong> {{ currentItem.instructor_note }}
            </NcNoteCard>
            <div v-if="awaitingFsrsRating" class="fsrs-rating-panel">
              <div class="fsrs-rating-title">{{ fsrsPromptText }}</div>
              <div class="fsrs-rating-buttons" role="radiogroup" :aria-label="t('learning', 'Review confidence')">
                <button
                  v-for="option in fsrsRatingOptions"
                  :key="option.id"
                  class="fsrs-btn"
                  :class="'fsrs-btn--' + option.tone"
                  :disabled="submitting"
                  :aria-keyshortcuts="option.keyHint"
                  :aria-label="fsrsOptionAriaLabel(option)"
                  @click="rateCard(option.rating)">
                  <span class="fsrs-btn-top">
                    <span class="fsrs-key">{{ option.keyHint }}</span>
                    <span class="fsrs-label">{{ option.label }}</span>
                  </span>
                  <span v-if="fsrsDetailedStats" class="fsrs-btn-meta">{{ option.intervalLabel }}</span>
                </button>
              </div>
            </div>
            <div v-else-if="aiAvailable" class="ai-explain-row">
              <NcButton v-if="!explainTaskId && !explainText" variant="tertiary" :disabled="explainLoading" @click="requestExplain">
                {{ explainLoading ? t('learning', 'Thinking...') : t('learning', '💡 Explain this') }}
              </NcButton>
              <div v-if="explainText" class="ai-explain-box">{{ explainText }}</div>
              <AiConsentHint v-if="aiConsentRequired" @granted="aiConsentRequired = false; requestExplain()" />
            </div>
            <NcButton v-if="!awaitingFsrsRating" variant="primary" wide @click="nextQuestion" class="next-btn">{{ currentIndex < dueQuestions.length - 1 ? t('learning', 'Next Question \u2192') : t('learning', 'See Results') }}</NcButton>
          </div>
          <div v-else class="answer-feedback">
            <NcNoteCard :type="lastAnswer ? 'success' : 'error'">{{ lastAnswer ? t('learning', 'Correct!') : t('learning', 'Incorrect') }}</NcNoteCard>
            <div class="answer-buttons-review">
              <div v-for="answer in currentItem.answers" :key="'fb-' + answer.id"
                   class="answer-btn-review"
                   :class="{
                     'answer-user-selected': isCurrentMulti ? lastSelectedAnswerIds.includes(answer.id) : lastSelectedAnswerId === answer.id,
                     'answer-correct': isRightOption(answer),
                     'answer-wrong-selected': (isCurrentMulti ? lastSelectedAnswerIds.includes(answer.id) : lastSelectedAnswerId === answer.id) && !isRightOption(answer)
                   }">
                <span v-if="isRightOption(answer)" class="answer-mark"><span aria-hidden="true">✓</span><span class="hidden-visually">{{ t('learning', 'Correct answer:') }}</span></span>
                {{ answer.text }}
              </div>
            </div>
            <!-- after a right answer the marked option already says it -->
            <div v-if="!lastAnswer || !getCorrectAnswer()" class="correct-answer-display">
              <template v-if="getCorrectAnswer()">
                <strong>{{ displayCorrectAnswerTexts.length > 1 ? t('learning', 'Correct answers:') : t('learning', 'Correct answer:') }}</strong>
                {{ getCorrectAnswer() }}
              </template>
              <em v-else>{{ t('learning', 'Correct answer hidden during active exam') }}</em>
            </div>
            <NcNoteCard v-if="currentItem.explanation" type="info"><QuestionText class="question-explanation" :text="currentItem.explanation" /></NcNoteCard>
            <RichFeedbackPanel :rich="richFeedback"
                               :answers="isOpenQuestion ? [] : (currentItem.answers || [])"
                               :selected-ids="isCurrentMulti ? lastSelectedAnswerIds : (lastSelectedAnswerId !== null ? [lastSelectedAnswerId] : [])" />
            <NcNoteCard v-if="currentItem.note_visible && currentItem.instructor_note" type="info">
              <strong>{{ t('learning', 'Note:') }}</strong> {{ currentItem.instructor_note }}
            </NcNoteCard>
            <div v-if="awaitingFsrsRating" class="fsrs-rating-panel">
              <div class="fsrs-rating-title">{{ fsrsPromptText }}</div>
              <div class="fsrs-rating-buttons" role="radiogroup" :aria-label="t('learning', 'Review confidence')">
                <button
                  v-for="option in fsrsRatingOptions"
                  :key="option.id"
                  class="fsrs-btn"
                  :class="'fsrs-btn--' + option.tone"
                  :disabled="submitting"
                  :aria-keyshortcuts="option.keyHint"
                  :aria-label="fsrsOptionAriaLabel(option)"
                  @click="rateCard(option.rating)">
                  <span class="fsrs-btn-top">
                    <span class="fsrs-key">{{ option.keyHint }}</span>
                    <span class="fsrs-label">{{ option.label }}</span>
                  </span>
                  <span v-if="fsrsDetailedStats" class="fsrs-btn-meta">{{ option.intervalLabel }}</span>
                </button>
              </div>
            </div>
            <div v-else-if="aiAvailable" class="ai-explain-row">
              <NcButton v-if="!explainTaskId && !explainText" variant="tertiary" :disabled="explainLoading" @click="requestExplain">
                {{ explainLoading ? t('learning', 'Thinking...') : t('learning', '💡 Explain this') }}
              </NcButton>
              <div v-if="explainText" class="ai-explain-box">{{ explainText }}</div>
              <AiConsentHint v-if="aiConsentRequired" @granted="aiConsentRequired = false; requestExplain()" />
            </div>
            <NcButton v-if="!awaitingFsrsRating" variant="primary" wide @click="nextQuestion" class="next-btn">{{ currentIndex < dueQuestions.length - 1 ? t('learning', 'Next Question \u2192') : t('learning', 'See Results') }}</NcButton>
          </div>
        </QuestionConceal>
      </div>
    </div>

    <div v-else class="review-complete">
      <h3>{{ t('learning', 'Review Complete!') }}</h3>
      <div v-if="streak.current_streak > 0" class="streak-banner"><span class="streak-flames"><span v-for="i in Math.min(streak.current_streak, 7)" :key="i" class="streak-flame" :style="{ animationDelay: (i * 0.1) + 's' }">&#x1F525;</span></span> {{ t('learning', 'Day {n}!', { n: streak.current_streak }) }}</div>
      <div class="session-stats">
        <div class="session-stat correct"><div class="session-stat-value">{{ sessionCorrect }}</div><div class="session-stat-label">{{ t('learning', 'Correct') }}</div></div>
        <div class="session-stat incorrect"><div class="session-stat-value">{{ sessionIncorrect }}</div><div class="session-stat-label">{{ t('learning', 'Incorrect') }}</div></div>
        <div class="session-stat accuracy"><div class="session-stat-value" ref="leitnerAccuracy">{{ sessionAccuracy }}%</div><div class="session-stat-label">{{ t('learning', 'Accuracy') }}</div></div>
      </div>
      <div class="review-complete-actions">
        <NcButton variant="primary" @click="continueLearning">{{ t('learning', 'Keep Learning') }}</NcButton>
        <NcButton variant="secondary" @click="finishReview">{{ t('learning', 'Back to Dashboard') }}</NcButton>
      </div>
      <BadgeUnlock :badges="newBadges" />
      <LevelUpOverlay :levelBefore="levelBefore" :levelAfter="levelAfter" />
    </div>
  </div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton';
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard';
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar';
import axios from '@nextcloud/axios';
import { generateUrl } from '@nextcloud/router';
import { showSuccess, showError } from '@nextcloud/dialogs';
import { celebrateMastery, celebrateStreak, isStreakMilestone } from '../confetti.js';
import { countUp } from '../countUp.js';
import BadgeUnlock from './BadgeUnlock.vue';
import QuestionText from './QuestionText.vue';
import QuestionScenario from './QuestionScenario.vue';
import QuestionHint from './QuestionHint.vue';
import RichFeedbackPanel from './RichFeedbackPanel.vue';
import QuestionMediaPlayer from './QuestionMediaPlayer.vue';
import QuestionConceal from './QuestionConceal.vue';
import LevelUpOverlay from './LevelUpOverlay.vue';
import PbqRenderer from './PbqRenderer.vue';
import QuestionLanguageSwitcher from './QuestionLanguageSwitcher.vue';
import { modeClosedMessage } from '../utils/modeGate.js';
import { correctIdsFrom, isRightOption } from '../utils/answerReview.js';
import hintMixin from '../hintMixin.js';
import AiConsentHint from './AiConsentHint.vue';
import { isConsentRefusal } from '../utils/aiConsent.js';
import { useOptionalVirtuProfStore } from '../stores/virtuProfStore.js';
import { buildFsrsRatingOptions, previewFsrsReview } from '../utils/fsrsScheduler';

export default {
  name: 'LeitnerMode',
  components: { QuestionText, AiConsentHint, QuestionScenario, QuestionHint, RichFeedbackPanel, QuestionMediaPlayer, QuestionConceal, NcButton, NcNoteCard, NcProgressBar, BadgeUnlock, LevelUpOverlay, PbqRenderer, QuestionLanguageSwitcher },
  mixins: [hintMixin],
  props: {
    poolId: { type: Number, required: true },
    courseId: { type: Number, default: null },
    contentLanguage: { type: String, default: '' },
    fsrsDetailedStats: { type: Boolean, default: false },
  },
  emits: ['back'],
  data() {
    return {
      initialized: false, initializing: false, initError: null,
      stats: { total: 0, due_count: 0, accuracy: 0, mastery_percentage: 0, total_answered: 0 },
      dueQuestions: [], started: false, currentIndex: 0, answered: false, submitting: false,
      lastAnswer: false, lastMoveTarget: 0, lastCorrectAnswerText: '', lastCorrectAnswerTexts: [], lastCorrectAnswerIds: [], showResults: false, sessionCorrect: 0, sessionIncorrect: 0,
      awaitingFsrsRating: false,
      pendingAnswerPayload: null,
      lastSubmittedRating: null,
      lastReviewResult: null,
      fsrsIntervalNotice: '',
      fsrsIntervalNoticeVisible: false,
      fsrsIntervalNoticeTimer: null,
      selectedAnswerIds: [],
      // #66: rich_feedback of the answer response
      richFeedback: null,
      // #66: question_media of the answer response (dialog tracks with grant, cues)
      questionMedia: null,
      // #66: the player asks to keep the question hidden until its spoken intro has been heard
      questionConcealed: false,
      lastSelectedAnswerId: null,
      lastSelectedAnswerIds: [],
      openAnswer: '',
      lastOpenAnswer: '',
      pbqPoints: 0, pbqMaxPoints: 1,
      streak: { current_streak: 0, longest_streak: 0, is_active_today: false },
      newBadges: [],
      levelBefore: 0,
      levelAfter: 0,
      boxLabels: { 1: t('learning', 'New — needs repetition soon'), 2: t('learning', 'Unstable — comes back often'), 3: t('learning', 'Improving — regular refresh'), 4: t('learning', 'Solid — longer gaps'), 5: t('learning', 'Stable — rarely needed') },
      // AI explain
      aiAvailable: false,
      explainLoading: false,
      explainTaskId: null,
      explainText: '',
      aiConsentRequired: false,
      explainPollTimer: null,
      questionLanguage: this.contentLanguage || '',
    };
  },
  computed: {
    currentItem() { return this.dueQuestions[this.currentIndex] || null; },
    isCurrentMulti() { return this.currentItem && this.currentItem.question_type === 'multi'; },
    // #66: the chosen answers, for the spoken explanation of each
    mediaSelectedIds() {
      if (this.isCurrentMulti) return this.lastSelectedAnswerIds;
      return this.lastSelectedAnswerId !== null ? [this.lastSelectedAnswerId] : [];
    },
    isOpenQuestion() { return this.currentItem && this.currentItem.question_type === 'open'; },
    isPbq() { return this.currentItem && this.currentItem.question_type === 'pbq'; },
    questionOnScreen() {
      return this.started && !this.showResults && this.currentItem ? `${this.currentIndex}:${this.currentItem.id}` : ''
    },
    reviewProgress() { return this.dueQuestions.length === 0 ? 0 : ((this.currentIndex + (this.answered ? 1 : 0)) / this.dueQuestions.length) * 100; },
    reviewBoxIndicator() {
      if (!this.currentItem) return '';
      const currentBox = this.lastReviewResult?.old_box || parseInt(this.currentItem.box, 10) || 1;
      if (!this.answered) {
        return t('learning', 'Box') + ' ' + currentBox
      }
      if (this.awaitingFsrsRating) {
        return t('learning', 'Box') + ' ' + currentBox + ' · ' + t('learning', 'Choose how this card felt')
      }
      return t('learning', 'Box') + ' ' + currentBox + ' → ' + t('learning', 'Box') + ' ' + this.lastMoveTarget
    },
    leitnerMetaHint() {
      const item = this.currentItem;
      if (!item) return '';
      if (this.answered) {
        if (this.fsrsDetailedStats) {
          const stats = this.fsrsStats;
          if (stats.stability > 0 || stats.difficulty > 0 || stats.retrievability > 0) {
            return t('learning', 'Stability: {stability}d · Difficulty: {difficulty}% · Retrieval: {retrievability}%', {
              stability: this.formatFsrsNumber(stats.stability),
              difficulty: Math.round(stats.difficulty * 100),
              retrievability: Math.round(stats.retrievability * 100),
            })
          }
        }
        if (this.awaitingFsrsRating) {
          return this.lastAnswer
            ? t('learning', 'How easy was this card for you?')
            : t('learning', 'Incorrect answers are scheduled as repeat automatically.')
        }
        if ((this.lastSubmittedRating || 0) <= 2) {
          return t('learning', 'This card was difficult for you, so it will return sooner.')
        }
        return t('learning', 'This card felt easier, so the next review can wait longer.')
      }
      const box = parseInt(item.box, 10) || 1;
      const boxLabel = 'Box ' + box;
      // If last answer was wrong (box 1 and incorrect_count > 0), show "last answer wrong"
      if (box === 1 && parseInt(item.incorrect_count, 10) > 0) {
        return boxLabel + ' \u00B7 ' + t('learning', 'Last answer wrong');
      }
      // Show how long overdue
      const nextReview = parseInt(item.next_review, 10);
      if (nextReview > 0) {
        const nowSec = Math.floor(Date.now() / 1000);
        const overdueDays = Math.floor((nowSec - nextReview) / 86400);
        if (overdueDays > 0) {
          return boxLabel + ' \u00B7 ' + n('learning', 'Fällig seit %n Tag', 'Fällig seit %n Tagen', overdueDays);
        }
        return boxLabel + ' \u00B7 ' + t('learning', 'Due today');
      }
      return boxLabel;
    },
    sessionAccuracy() { const total = this.sessionCorrect + this.sessionIncorrect; return total > 0 ? Math.round(this.sessionCorrect / total * 100) : 0; },
    effectiveContentLanguage() { return this.questionLanguage || ''; },
    fsrsStats() {
      const source = this.lastReviewResult || this.currentItem || {}
      return {
        stability: Number(source.stability || 0),
        difficulty: Number(source.difficulty || 0),
        retrievability: Number(source.retrievability || 0),
      }
    },
    fsrsStabilityVisible() {
      return this.fsrsDetailedStats && this.answered && this.fsrsStats.stability > 0
    },
    fsrsStabilityPercent() {
      if (!this.fsrsStabilityVisible) return 0
      return Math.min(100, Math.round((this.fsrsStats.stability / 21) * 100))
    },
    fsrsStabilityLabel() {
      return t('learning', '{n} days stability', { n: this.formatFsrsNumber(this.fsrsStats.stability) })
    },
    fsrsPromptText() {
      if (!this.awaitingFsrsRating) return ''
      return this.lastAnswer
        ? t('learning', 'How should the next review be scheduled?')
        : t('learning', 'Wrong answers are repeated soon. Confirm the repeat to continue.')
    },
    fsrsRatingOptions() {
      if (!this.awaitingFsrsRating || !this.currentItem) return []
      if (!this.lastAnswer) {
        return [{
          id: 'again',
          keyHint: '1',
          rating: 1,
          tone: 'again',
          label: this.labelForFsrsOption('again'),
          intervalLabel: t('learning', 'Soon again'),
          preview: previewFsrsReview(this.currentItem, 1),
        }]
      }
      const baseOptions = buildFsrsRatingOptions(this.currentItem, this.fsrsDetailedStats).map(option => ({
        ...option,
        label: this.labelForFsrsOption(option.id),
        intervalLabel: this.formatFsrsInterval(option.preview.intervalDays),
      }))
      const guessedOption = {
        id: 'guessed',
        keyHint: 'G',
        rating: 1,
        tone: 'guessed',
        label: this.labelForFsrsOption('guessed'),
        intervalLabel: this.formatFsrsInterval(previewFsrsReview(this.currentItem, 1).intervalDays),
        preview: previewFsrsReview(this.currentItem, 1),
      }
      return [guessedOption, ...baseOptions]
    },
    displayCorrectAnswerTexts() {
      if (this.currentItem && Array.isArray(this.currentItem.answers)) {
        const texts = this.currentItem.answers
          .filter(answer => answer.is_correct)
          .map(answer => answer.text)
          .filter(Boolean);
        if (texts.length > 0) {
          return texts;
        }
      }
      return Array.isArray(this.lastCorrectAnswerTexts) ? this.lastCorrectAnswerTexts.filter(Boolean) : [];
    },
  },
  mounted() {
    this.checkInitialized();
    this.fetchStreak();
    this.checkAiAvailable();
    this.emitVirtuProf('leitner-first-start');
    window.addEventListener('keydown', this.handleFsrsKeydown);
  },
  watch: {
    // each question begins at the top of the screen: below the course header, the verdict and the
    // next step (rating, next question) were out of view after every answer
    questionOnScreen: {
      flush: 'post',
      handler(key) {
        if (key) this.$refs.review?.scrollIntoView?.({ block: 'start' })
      },
    },
    // before the answer the page can be too short to scroll that far
    answered: {
      flush: 'post',
      handler(answered) {
        if (answered) this.$refs.review?.scrollIntoView?.({ block: 'start' })
      },
    },
    contentLanguage(newLang, oldLang) {
      if (!this.questionLanguage || this.questionLanguage === oldLang) {
        this.questionLanguage = newLang || '';
      }
    },
    questionLanguage() {
      this.refreshDueQuestionsForLanguage();
    },
    currentItem: {
      handler(q) {
        if (!q) return;
        useOptionalVirtuProfStore()?.updateContext({
          poolId: this.poolId,
          // GitHub #40: VirtuProf merges contexts, so a null here wiped the course a pool opened
          // from a course carries (App.vue); the question then went to the admin inbox.
          ...(this.courseId ? { courseId: this.courseId } : {}),
          questionContext: {
            questionText: q.text || '',
            answers: (q.answers || []).map(a => a.text || a),
            correctAnswerIndex: this.getCorrectAnswerIndex(q),
            explanation: q.explanation || null,
            questionId: q.question_id || q.id || null,
          },
        });
      },
      immediate: true,
    },
  },
  beforeUnmount() {
    // A running explanation poll would otherwise go on after leaving the view (audit #101).
    clearInterval(this.explainPollTimer);
    useOptionalVirtuProfStore()?.updateContext({ questionContext: null });
    window.removeEventListener('keydown', this.handleFsrsKeydown);
    this.clearFsrsIntervalNotice();
  },
  methods: {
    getCorrectAnswerIndex(q) {
      if (!q || !q.answers) return null;
      const idx = q.answers.findIndex(a => a.is_correct || a.correct);
      return idx >= 0 ? idx : null;
    },
    emitVirtuProf(triggerId, context = {}) {
      useOptionalVirtuProfStore()?.trigger(triggerId, context);
    },
    formatFsrsNumber(value) {
      const numeric = Number(value || 0)
      return numeric >= 10 ? Math.round(numeric) : numeric.toFixed(1)
    },
    formatFsrsInterval(intervalDays) {
      const safeDays = Math.max(1, Number(intervalDays) || 1)
      return n('learning', '%n Tag', '%n Tage', safeDays)
    },
    labelForFsrsOption(id) {
      const labels = this.fsrsDetailedStats
        ? {
            guessed: t('learning', 'Guessed'),
            again: t('learning', 'Again'),
            hard: t('learning', 'Hard'),
            good: t('learning', 'Good'),
            easy: t('learning', 'Easy'),
          }
        : {
            guessed: t('learning', 'Guessed'),
            again: t('learning', 'Again'),
            hard: t('learning', 'That was hard'),
            good: t('learning', 'Good'),
            easy: t('learning', 'That was easy'),
          }
      return labels[id] || t('learning', 'Good')
    },
    fsrsOptionAriaLabel(option) {
      const label = option?.label || t('learning', 'Good')
      // "Soon again" is no span of time and does not fit behind "in"
      if (!option?.preview || (option.id === 'again' && !this.lastAnswer)) {
        return `${label} — ${option?.intervalLabel || t('learning', 'Soon again')}`
      }
      const days = Math.max(1, Number(option.preview.intervalDays) || 1)
      return n('learning', '{label} — nächste Wiederholung in %n Tag', '{label} — nächste Wiederholung in %n Tagen', days, { label })
    },
    badgeDisplayName(badge) {
      return badge?.badge_name || badge?.name || badge?.title || t('learning', 'New badge');
    },
    appendNewBadges(badges) {
      if (!Array.isArray(badges) || badges.length === 0) {
        return;
      }
      this.newBadges = [...this.newBadges, ...badges];
      this.emitVirtuProf('badge-earned', { badgeName: this.badgeDisplayName(badges[0]) });
    },
    dueParams() {
      const params = { poolId: this.poolId, limit: 20 };
      if (this.courseId) {
        params.courseId = this.courseId;
      }
      if (this.effectiveContentLanguage) {
        params.lang = this.effectiveContentLanguage;
      }
      return params;
    },
    // A language switch only swaps the translated text into the running queue. The fresh due list
    // no longer holds the cards already rated this session and is re-sorted, so replacing the queue
    // with it skipped unseen cards and moved currentItem (audit 2026-11). Length, order, the current
    // card and all scheduling fields stay; cards the server did not return keep their text.
    mergeFutureDueQuestions(translatedQuestions) {
      if (!Array.isArray(translatedQuestions) || translatedQuestions.length === 0) {
        return this.dueQuestions;
      }
      const translatedById = new Map();
      for (const translated of translatedQuestions) {
        if (translated && translated.id !== undefined && translated.id !== null) {
          translatedById.set(String(translated.id), translated);
        }
      }
      return this.dueQuestions.map((item) => {
        const translated = item ? translatedById.get(String(item.id)) : null;
        if (!translated) {
          return item;
        }
        const merged = { ...item };
        for (const field of ['text', 'explanation', 'scenario', 'pbq_config']) {
          if (Object.prototype.hasOwnProperty.call(translated, field)) {
            merged[field] = translated[field];
          }
        }
        if (Array.isArray(item.answers) && Array.isArray(translated.answers)) {
          const answerTextById = new Map(translated.answers.map((answer) => [String(answer.id), answer.text]));
          merged.answers = item.answers.map((answer) => (answerTextById.has(String(answer.id))
            ? { ...answer, text: answerTextById.get(String(answer.id)) }
            : answer));
        }
        return merged;
      });
    },
    async refreshDueQuestionsForLanguage() {
      if (!this.started || this.showResults || this.dueQuestions.length === 0) {
        return;
      }
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/leitner/due'), { params: this.dueParams() });
        if (Array.isArray(r.data)) {
          this.dueQuestions = this.mergeFutureDueQuestions(r.data);
          this.lastCorrectAnswerTexts = this.displayCorrectAnswerTexts;
        }
      } catch (e) {
        // Language refresh is best-effort only.
      }
    },
    async checkInitialized() {
      this.initError = null;
      try {
        const params = { poolId: this.poolId }
        if (this.courseId) {
          params.courseId = this.courseId
        }
        const r = await axios.get(generateUrl('/apps/learning/api/leitner/stats'), { params })
        this.stats = r.data
        this.initialized = this.stats.total > 0
      }
      catch (e) { this.initError = t('learning', 'Failed to load Leitner stats.'); }
    },
    async initialize() {
      this.initializing = true;
      try {
        const payload = { poolId: this.poolId }
        if (this.courseId) {
          payload.courseId = this.courseId
        }
        await axios.post(generateUrl('/apps/learning/api/leitner/initialize'), payload)
        showSuccess(t('learning', 'Leitner system initialized'))
        await this.checkInitialized()
      }
      catch (e) { showError(modeClosedMessage(e) || e.response?.data?.error || t('learning', 'Failed to initialize')); }
      finally { this.initializing = false; }
    },
    async startReview() {
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/leitner/due'), { params: this.dueParams() });
        this.dueQuestions = r.data;
        if (this.dueQuestions.length > 0) {
          this.started = true;
          this.currentIndex = 0;
          this.answered = false;
          this.awaitingFsrsRating = false;
          this.pendingAnswerPayload = null;
          this.lastReviewResult = null;
          this.lastSubmittedRating = null;
          this.sessionCorrect = 0;
          this.sessionIncorrect = 0;
          this.levelBefore = 0;
          this.levelAfter = 0;
          this.clearFsrsIntervalNotice();
        }
      } catch (e) { showError(modeClosedMessage(e) || t('learning', 'Failed to load review questions')); }
    },
    buildAnswerRequest(payload, preview = false, rating = null) {
      return {
        ...payload,
        ...(rating !== null ? { rating } : {}),
        ...(preview ? { preview: true } : {}),
        ...(this.effectiveContentLanguage ? { lang: this.effectiveContentLanguage } : {}),
      }
    },
    // The review marks the right options from the answer response: is_correct never reaches a learner.
    isRightOption(answer) {
      return isRightOption(answer, this.lastCorrectAnswerIds)
    },
    applyAnswerPreview(payload, data) {
      this.pendingAnswerPayload = { ...payload }
      this.awaitingFsrsRating = true
      this.lastReviewResult = null
      this.lastSubmittedRating = null
      this.lastAnswer = data.correct
      this.lastMoveTarget = 0
      this.answered = true
      this.pbqPoints = data.pbq_points ?? 0
      this.pbqMaxPoints = data.pbq_max_points ?? 1
      this.lastCorrectAnswerText = data.correct_answer_text || ''
      this.lastCorrectAnswerTexts = data.correct_answer_texts || [this.lastCorrectAnswerText]
      this.lastCorrectAnswerIds = correctIdsFrom(data)
      this.richFeedback = data.rich_feedback ?? null
      this.questionMedia = data.question_media ?? null
      if (data.correct) this.sessionCorrect++
      else this.sessionIncorrect++
    },
    applyFinalReview(data, fallbackRating) {
      this.awaitingFsrsRating = false
      this.pendingAnswerPayload = null
      this.lastReviewResult = data
      this.lastSubmittedRating = data.rating || fallbackRating
      this.lastMoveTarget = data.new_box
      this.pbqPoints = data.pbq_points ?? this.pbqPoints
      this.pbqMaxPoints = data.pbq_max_points ?? this.pbqMaxPoints
      this.lastCorrectAnswerText = data.correct_answer_text || this.lastCorrectAnswerText
      this.lastCorrectAnswerTexts = data.correct_answer_texts || this.lastCorrectAnswerTexts
      const finalIds = correctIdsFrom(data)
      if (finalIds.length) this.lastCorrectAnswerIds = finalIds
      this.richFeedback = data.rich_feedback ?? this.richFeedback
      this.questionMedia = data.question_media ?? this.questionMedia
      if (this.currentItem) {
        this.currentItem.box = data.new_box
        this.currentItem.last_rating = data.rating
        this.currentItem.stability = data.stability
        this.currentItem.difficulty = data.difficulty
        this.currentItem.retrievability = data.retrievability
        this.currentItem.next_review = data.next_review
        this.currentItem.last_reviewed = Math.floor(Date.now() / 1000)
      }
      if (data.interval_days) {
        this.showFsrsIntervalNotice(data.interval_days)
      }
      if (data.new_box === 5) {
        celebrateMastery()
      }
      this.appendNewBadges(data.newly_earned_badges)
      if (data.level_before && data.level_after) {
        // Session-wide: the level at the first answer against the latest one, so a level-up
        // in the middle of the review is not overwritten by later answers (audit #102).
        if (!this.levelBefore) this.levelBefore = data.level_before
        this.levelAfter = data.level_after
      }
      if (data.first_fsrs_review) {
        this.emitVirtuProf('fsrs-first-use', { intervalDays: data.interval_days || 1 })
      }
    },
    async submitLeitnerAnswer(payload, errorText, preview = false, rating = null) {
      this.submitting = true
      try {
        const response = await axios.post(
          generateUrl('/apps/learning/api/leitner/answer'),
          this.buildAnswerRequest(payload, preview, rating),
        )
        if (preview) {
          this.applyAnswerPreview(payload, response.data)
        } else {
          this.applyFinalReview(response.data, rating)
        }
      } catch (e) {
        showError(errorText)
      } finally {
        this.submitting = false
      }
    },
    showFsrsIntervalNotice(intervalDays) {
      this.clearFsrsIntervalNotice()
      this.fsrsIntervalNotice = n('learning', 'Nächste Wiederholung in %n Tag', 'Nächste Wiederholung in %n Tagen', intervalDays)
      this.fsrsIntervalNoticeVisible = true
      this.fsrsIntervalNoticeTimer = window.setTimeout(() => {
        this.fsrsIntervalNoticeVisible = false
      }, 1500)
    },
    clearFsrsIntervalNotice() {
      if (this.fsrsIntervalNoticeTimer) {
        window.clearTimeout(this.fsrsIntervalNoticeTimer)
      }
      this.fsrsIntervalNoticeTimer = null
      this.fsrsIntervalNoticeVisible = false
      this.fsrsIntervalNotice = ''
    },
    handleFsrsKeydown(event) {
      if (!this.awaitingFsrsRating || this.submitting) return
      const tagName = event.target?.tagName
      if (tagName && ['INPUT', 'TEXTAREA', 'SELECT'].includes(tagName)) return
      const option = this.fsrsRatingOptions.find(entry => entry.keyHint === event.key)
      if (!option) return
      event.preventDefault()
      this.rateCard(option.rating)
    },
    async rateCard(rating) {
      if (!this.pendingAnswerPayload) return
      await this.submitLeitnerAnswer(this.pendingAnswerPayload, t('learning', 'Failed to save review rating'), false, rating)
    },
    toggleMultiAnswer(answerId) {
      var idx = this.selectedAnswerIds.indexOf(answerId);
      if (idx >= 0) {
        this.selectedAnswerIds.splice(idx, 1);
      } else {
        this.selectedAnswerIds.push(answerId);
      }
    },
    async submitOpenAnswer() {
      this.lastOpenAnswer = this.openAnswer;
      await this.submitLeitnerAnswer({
        itemId: this.currentItem.id,
        answerText: this.openAnswer,
      }, t('learning', 'Failed to submit answer'), true)
    },
    async submitPbqAnswer(pbqAnswers) {
      await this.submitLeitnerAnswer({
          itemId: this.currentItem.id,
          pbqAnswers,
      }, t('learning', 'Failed to submit answer'), true)
    },
    async submitMultiAnswer() {
      this.lastSelectedAnswerIds = this.selectedAnswerIds.slice();
      await this.submitLeitnerAnswer({
          itemId: this.currentItem.id,
          answerIds: this.selectedAnswerIds,
      }, t('learning', 'Failed to record answer'), true)
    },
    async submitAnswer(answer) {
      this.lastSelectedAnswerId = answer.id;
      await this.submitLeitnerAnswer({
          itemId: this.currentItem.id,
          answerId: answer.id,
      }, t('learning', 'Failed to record answer'), true)
    },
    getCorrectAnswer() {
      if (this.displayCorrectAnswerTexts.length > 1) {
        return this.displayCorrectAnswerTexts.join(', ');
      }
      return this.displayCorrectAnswerTexts[0] || this.lastCorrectAnswerText || '';
    },
    async checkAiAvailable() {
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/ai/available'));
        this.aiAvailable = !!r.data.available;
      } catch (e) { this.aiAvailable = false; }
    },
    async requestExplain() {
      if (!this.currentItem) return;
      this.explainLoading = true;
      this.explainText = '';
      this.aiConsentRequired = false;
      this.explainTaskId = null;
      clearInterval(this.explainPollTimer);
      try {
        const payload = { questionId: this.currentItem.question_id || this.currentItem.id };
        if (this.isOpenQuestion) payload.answerText = this.lastOpenAnswer;
        else if (this.isCurrentMulti) payload.selectedAnswerIds = this.lastSelectedAnswerIds;
        else if (this.lastSelectedAnswerId) payload.selectedAnswerId = this.lastSelectedAnswerId;
        const r = await axios.post(generateUrl('/apps/learning/api/ai/explain'), payload);
        this.explainTaskId = r.data.taskId;
        this.pollExplain();
      } catch (e) {
        if (isConsentRefusal(e)) {
          this.aiConsentRequired = true;
        }
        this.explainLoading = false;
      }
    },
    pollExplain() {
      if (!this.explainTaskId) return;
      this.explainPollTimer = setInterval(async () => {
        try {
          const r = await axios.get(generateUrl('/apps/learning/api/ai/status/{taskId}', { taskId: this.explainTaskId }));
          if (r.data.status === 'completed') {
            clearInterval(this.explainPollTimer);
            const questions = r.data.questions || [];
            // For explain, the output text is in the raw task output
            this.explainText = r.data.output || (questions.length > 0 ? JSON.stringify(questions[0]) : t('learning', 'No explanation available'));
            this.explainLoading = false;
          } else if (r.data.status === 'failed') {
            this.explainFailed();
          }
        } catch (e) {
          this.explainFailed();
        }
      }, 1500);
    },
    explainFailed() {
      // Without resetting the task the button stayed hidden and there was no way to retry, and
      // no message said why the explanation never came (audit #101).
      clearInterval(this.explainPollTimer);
      this.explainPollTimer = null;
      this.explainTaskId = null;
      this.explainLoading = false;
      showError(t('learning', 'The AI explanation could not be generated. Please try again.'));
    },
    async nextQuestion() {
      clearInterval(this.explainPollTimer);
      this.explainTaskId = null; this.explainText = ''; this.explainLoading = false;
      this.clearFsrsIntervalNotice();
      if (this.currentIndex < this.dueQuestions.length - 1) { this.currentIndex++; this.answered = false; this.richFeedback = null; this.questionMedia = null; this.awaitingFsrsRating = false; this.pendingAnswerPayload = null; this.lastReviewResult = null; this.lastSubmittedRating = null; this.selectedAnswerIds = []; this.lastSelectedAnswerId = null; this.lastSelectedAnswerIds = []; this.openAnswer = ''; this.lastOpenAnswer = ''; }
      else {
        const oldStreak = this.streak.current_streak;
        await this.fetchStreak();
        if (this.streak.current_streak > 0 && isStreakMilestone(this.streak.current_streak) && this.streak.current_streak > oldStreak) {
          celebrateStreak(this.streak.current_streak);
          this.emitVirtuProf('streak-milestone', { days: this.streak.current_streak });
        }
        this.showResults = true;
        this.$nextTick(() => {
          if (this.$refs.leitnerAccuracy) {
            countUp(this.$refs.leitnerAccuracy, this.sessionAccuracy, 1000, '%');
          }
        });
      }
    },
    async fetchStreak() {
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/streak'));
        this.streak = r.data;
      } catch (e) { /* streak is optional, ignore errors */ }
    },
    boxPercentage(n) { return this.stats.total === 0 ? 0 : Math.round((this.stats['box_' + n] || 0) / this.stats.total * 100); },
    finishReview() { this.levelBefore = 0; this.levelAfter = 0; this.started = false; this.currentIndex = 0; this.answered = false; this.richFeedback = null; this.questionMedia = null; this.awaitingFsrsRating = false; this.pendingAnswerPayload = null; this.lastSubmittedRating = null; this.lastReviewResult = null; this.showResults = false; this.openAnswer = ''; this.lastOpenAnswer = ''; this.clearFsrsIntervalNotice(); this.checkInitialized(); this.fetchStreak(); },
    continueLearning() { this.finishReview(); this.$emit('back'); }
  }
};
</script>

<style scoped>
/* #66: explanations are authored with paragraphs (\n); keep them. */
.question-explanation { white-space: pre-line; }
.leitner-init { text-align: center; padding: 60px 20px; }
.leitner-init h3 { font-size: 24px; margin-bottom: 12px; color: var(--color-main-text); }
.leitner-init p { color: var(--color-text-maxcontrast); margin-bottom: 24px; }
.init-actions { display: flex; justify-content: center; gap: 8px; }
.due-banner { margin-bottom: 24px; }
.stats-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: 12px; margin-bottom: 24px; }
.stat-card { text-align: center; padding: 16px 8px; background: var(--color-main-background); border: 1px solid var(--color-border); border-radius: var(--border-radius-large); }
.stat-value { font-size: 28px; font-weight: 700; color: var(--color-primary-element); }
.stat-label { font-size: 12px; color: var(--color-text-maxcontrast); margin-top: 4px; }
.section-title { font-size: 16px; font-weight: 600; margin-bottom: 12px; color: var(--color-main-text); }
.box-grid { display: grid; grid-template-columns: repeat(5, 1fr); gap: 12px; margin-bottom: 24px; }
.box-card { padding: 16px; border-radius: var(--border-radius-large); border: 2px solid var(--color-border); background: var(--color-main-background); transition: transform 0.2s, box-shadow 0.2s; }
.box-card:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.1); }
.box-card.box-1 { border-color: var(--color-error); }
.box-card.box-2 { border-color: var(--color-warning); }
.box-card.box-3 { border-color: var(--color-primary-element); }
.box-card.box-4 { border-color: var(--color-primary-element-light); }
.box-card.box-5 { border-color: var(--color-success); }
.box-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px; }
.box-number { font-size: 12px; font-weight: 600; color: var(--color-main-text); }
.box-count { font-size: 24px; font-weight: 700; color: var(--color-main-text); }
.box-label { font-size: 13px; font-weight: 600; color: var(--color-text-maxcontrast); margin-bottom: 8px; }
.mastery-section { margin-bottom: 24px; }
.mastery-header { display: flex; justify-content: space-between; margin-bottom: 8px; font-weight: 500; color: var(--color-main-text); }
.mastery-pct { color: var(--color-primary-element); font-weight: 700; }
.action-buttons { text-align: center; }
.review-header { margin-bottom: 24px; }
.review-counter { text-align: center; font-size: 16px; font-weight: 600; margin-bottom: 8px; color: var(--color-primary-element); }
.review-card { position: relative; max-width: 700px; margin: 0 auto; padding: 60px 32px 32px; border: 2px solid var(--color-border); border-radius: 12px; background: var(--color-main-background); }
.review-box-indicator { font-size: 12px; color: var(--color-text-maxcontrast); margin-bottom: 16px; }
.question-text { font-size: 20px; line-height: 1.6; margin-bottom: 24px; font-weight: 500; color: var(--color-main-text); }
.answer-options { display: grid; gap: 10px; }
.answer-btn { padding: 14px 16px; border: 2px solid var(--color-border); border-radius: var(--border-radius-large); background: var(--color-main-background); cursor: pointer; text-align: start; font-size: 15px; transition: all 0.2s; min-height: 52px; color: var(--color-main-text); }
.answer-btn:hover:not(:disabled) { border-color: var(--color-primary-element); background: var(--color-primary-element-light); }
.answer-btn:disabled { opacity: 0.7; cursor: wait; }
.answer-btn.answer-selected { border-color: var(--color-primary-element); background: color-mix(in srgb, var(--color-primary-element) 12%, var(--color-main-background)); color: var(--color-primary-element); font-weight: 600; }
.multi-hint { text-align: center; font-size: 14px; font-weight: 600; color: var(--color-primary-element); margin-bottom: 16px; padding: 8px; background: color-mix(in srgb, var(--color-primary-element) 8%, transparent); border-radius: 8px; }
.multi-submit-area { grid-column: 1 / -1; text-align: center; margin-top: 8px; }
.answer-feedback { margin-top: 20px; }
.correct-answer-display { padding: 12px; background: var(--color-background-hover); border-radius: var(--border-radius); margin-bottom: 12px; color: var(--color-main-text); }
.leitner-review { scroll-margin-top: 12px; }
.next-btn { margin-top: 16px; }
.ai-explain-row { margin: 10px 0; }
.ai-explain-box { background: color-mix(in srgb, var(--color-primary-element) 8%, transparent); border-inline-start: 3px solid var(--color-primary-element); border-radius: var(--border-radius); padding: 10px 14px; font-size: 0.92em; color: var(--color-main-text); line-height: 1.5; }
.review-complete { text-align: center; padding: 40px 20px; }
.review-complete h3 { font-size: 28px; margin-bottom: 32px; color: var(--color-main-text); }
.review-complete-actions { display: flex; justify-content: center; gap: 12px; flex-wrap: wrap; }
.session-stats { display: flex; justify-content: center; gap: 32px; margin-bottom: 32px; }
.session-stat { text-align: center; }
.session-stat-value { font-size: 36px; font-weight: 700; }
.session-stat-label { font-size: 13px; color: var(--color-text-maxcontrast); margin-top: 4px; }
.session-stat.correct .session-stat-value { color: var(--color-success-text); }
.session-stat.incorrect .session-stat-value { color: var(--color-error-text); }
.session-stat.accuracy .session-stat-value { color: var(--color-primary-element); }
@media (max-width: 768px) {
  .box-grid { grid-template-columns: repeat(3, 1fr); }
  .stats-row { grid-template-columns: repeat(2, 1fr); }
  .session-stats { gap: 16px; }
  .session-stat-value { font-size: 28px; }
  .review-card { padding: 56px 20px 20px; }
}
@media (max-width: 480px) {
  .box-grid { grid-template-columns: repeat(2, 1fr); }
  .question-text { font-size: 17px; }
  .review-card { padding: 52px 16px 16px; }
  .leitner-init { padding: 30px 12px; }
}
.due-start-btn { margin-top: 8px; }
.streak-card { border-color: var(--color-warning); background: color-mix(in srgb, var(--color-warning) 8%, var(--color-main-background)); }
.streak-value { color: var(--color-warning-text); font-size: 2em; text-shadow: 0 0 12px color-mix(in srgb, var(--color-warning) 25%, transparent); }
.streak-flames { display: inline-flex; gap: 1px; }
.streak-flame { display: inline-block; animation: flame-dance 0.8s ease-in-out infinite alternate; }
@keyframes flame-dance { 0% { transform: translateY(0) scale(1); } 100% { transform: translateY(-2px) scale(1.15); } }
@media (prefers-reduced-motion: reduce) { .streak-flame { animation: none; } }
.streak-banner { font-size: 24px; font-weight: 700; color: var(--color-warning-text); margin-bottom: 16px; }
.answer-buttons-review { display: grid; gap: 8px; margin-bottom: 12px; }
.answer-btn-review { padding: 10px 14px; border: 2px solid var(--color-border); border-radius: var(--border-radius-large); font-size: 14px; color: var(--color-main-text); background: var(--color-main-background); }
.answer-btn-review.answer-correct { border-color: var(--color-success); background: color-mix(in srgb, var(--color-success) 10%, var(--color-main-background)); }
.answer-btn-review.answer-user-selected { border-color: var(--color-primary-element); }
/* not by colour alone, and the green of a right choice wins over the blue of the chosen one */
.answer-mark { margin-inline-end: 6px; font-weight: 700; color: var(--color-success-text, var(--color-main-text)); }
.answer-btn-review.answer-correct.answer-user-selected { border-color: var(--color-success); }
.answer-btn-review.answer-wrong-selected { border-color: var(--color-error); background: color-mix(in srgb, var(--color-error) 10%, var(--color-main-background)); }
.onboarding-hint { margin-bottom: 16px; }
.open-answer-area { display: flex; flex-direction: column; gap: 12px; align-items: center; }
.open-textarea { width: 100%; padding: 14px; font-size: 15px; border: 2px solid var(--color-border); border-radius: 12px; resize: vertical; min-height: 80px; box-sizing: border-box; }
.open-textarea:focus { border-color: var(--color-primary-element); outline: none; }
.open-answer-review { display: flex; flex-direction: column; gap: 8px; margin-bottom: 12px; }
.open-review-row { padding: 10px 14px; border-radius: 8px; background: var(--color-background-hover); font-size: 14px; line-height: 1.5; }
.leitner-meta-hint { font-size: 13px; color: var(--color-text-maxcontrast); margin-bottom: 16px; }
.fsrs-interval-notice {
  margin-bottom: 16px;
  padding: 10px 14px;
  border-radius: 12px;
  border: 1px solid color-mix(in srgb, var(--sim-accent, var(--color-primary-element)) 28%, var(--color-border));
  background: color-mix(in srgb, var(--sim-accent, var(--color-primary-element)) 10%, var(--color-main-background));
  color: var(--color-main-text);
  font-weight: 600;
  animation: fsrs-notice-fade 1.5s ease both;
}
.fsrs-stability {
  margin-bottom: 18px;
  padding: 12px 14px;
  border-radius: 12px;
  border: 1px solid var(--color-border);
  background: color-mix(in srgb, var(--color-primary-element) 6%, var(--color-main-background));
}
.fsrs-stability__header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  margin-bottom: 8px;
}
.fsrs-stability__label { font-size: 13px; color: var(--color-text-maxcontrast); }
.fsrs-stability__value { font-size: 13px; color: var(--color-main-text); }
.fsrs-stability__track {
  overflow: hidden;
  height: 8px;
  border-radius: 999px;
  background: color-mix(in srgb, var(--color-border) 55%, transparent);
}
.fsrs-stability__fill {
  height: 100%;
  border-radius: inherit;
  background: linear-gradient(90deg, var(--sim-warn, var(--color-warning)), var(--sim-accent, var(--color-primary-element)));
}
.fsrs-rating-panel {
  margin-top: 16px;
  padding: 16px;
  border-radius: 16px;
  border: 1px solid var(--color-border);
  background: color-mix(in srgb, var(--color-primary-element) 5%, var(--color-main-background));
}
.fsrs-rating-title {
  margin-bottom: 12px;
  font-size: 14px;
  font-weight: 600;
  color: var(--color-main-text);
}
.fsrs-rating-buttons {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 10px;
}
.fsrs-btn {
  --fsrs-tone: var(--color-primary-element);
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 8px;
  min-height: 72px;
  padding: 14px 16px;
  border: 2px solid var(--fsrs-tone);
  border-radius: 14px;
  background: color-mix(in srgb, var(--fsrs-tone) 10%, var(--color-main-background));
  color: var(--color-main-text);
  cursor: pointer;
  text-align: left;
  transition: transform 0.18s ease, box-shadow 0.18s ease, background 0.18s ease;
}
.fsrs-btn:hover:not(:disabled) {
  transform: translateY(-1px);
  box-shadow: 0 8px 18px color-mix(in srgb, var(--fsrs-tone) 18%, transparent);
  background: color-mix(in srgb, var(--fsrs-tone) 16%, var(--color-main-background));
}
.fsrs-btn:disabled { opacity: 0.7; cursor: wait; }
.fsrs-btn--again { --fsrs-tone: var(--sim-danger, var(--color-error)); }
.fsrs-btn--guessed { --fsrs-tone: var(--sim-warn, var(--color-warning)); }
.fsrs-btn--hard { --fsrs-tone: var(--sim-warn, var(--color-warning)); }
.fsrs-btn--good { --fsrs-tone: var(--color-primary-element); }
.fsrs-btn--easy { --fsrs-tone: var(--sim-accent, var(--color-primary-element)); }
.fsrs-btn-top { display: flex; align-items: center; gap: 10px; }
.fsrs-key {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 28px;
  border-radius: 999px;
  background: var(--fsrs-tone);
  color: #fff;
  font-size: 13px;
  font-weight: 700;
}
.fsrs-label { font-size: 15px; font-weight: 700; color: var(--color-main-text); }
.fsrs-btn-meta { font-size: 12px; color: var(--color-text-maxcontrast); }
@keyframes fsrs-notice-fade {
  0% { opacity: 0; transform: translateY(-4px); }
  15% { opacity: 1; transform: translateY(0); }
  70% { opacity: 1; transform: translateY(0); }
  100% { opacity: 0; transform: translateY(-4px); }
}
@media (max-width: 480px) {
  /* two in a row and without the keyboard hint: one below the other they ran off the screen */
  .fsrs-rating-panel { padding: 12px; }
  .fsrs-rating-buttons { grid-template-columns: repeat(auto-fit, minmax(min(110px, calc(50% - 4px)), 1fr)); gap: 8px; }
  .fsrs-btn { min-width: 0; min-height: 48px; padding: 8px 12px; justify-content: center; overflow-wrap: anywhere; }
  .fsrs-key { display: none; }
}
/* the band at the top is for the language switch; without one it only pushed the card down */
.review-card:not(:has(.question-language-switcher)) { padding-top: 24px; }
</style>
