<template>
  <div class="training-mode">
    <div v-if="!session && !loadError" class="training-start">
      <h3>{{ t('learning', 'Start Training Session') }}</h3>
      <p v-if="totalQuestions > 0">{{ t('learning', 'Test your knowledge with {n} questions', { n: totalQuestions }) }}</p>
      <NcEmptyContent v-else :name="t('learning', 'No questions')" :description="t('learning', 'No questions available for training')" />
      <div v-if="totalQuestions > 0" class="training-start-controls">
        <div v-if="hasSimulatorQuestions" class="question-type-filter">
          <button class="filter-pill" :class="{ active: activeQuestionType === null }" @click="activeQuestionType = null">
            <span class="filter-pill-icon">📝</span> {{ t('learning', 'All questions') }}
          </button>
          <button class="filter-pill" :class="{ active: activeQuestionType === 'pbq' }" @click="activeQuestionType = 'pbq'">
            <span class="filter-pill-icon">🖥️</span> {{ t('learning', 'Simulators only') }}
          </button>
        </div>
        <div class="start-actions">
          <NcButton variant="primary" @click="startTraining" :disabled="starting">{{ starting ? t('learning', 'Starting...') : (activeQuestionType === 'pbq' ? t('learning', 'Start simulator training') : t('learning', 'Start Training')) }}</NcButton>
          <NcButton variant="tertiary" @click="$emit('back')">{{ t('learning', 'Back') }}</NcButton>
        </div>
      </div>
      <div v-else class="start-actions">
        <!-- GitHub #34: an empty pool left instructors at a dead end; the way to add questions
             (the Manage tab) was not named anywhere on this screen. -->
        <NcButton v-if="canManage" variant="primary" class="training-add-questions" @click="$emit('manage')">{{ t('learning', 'Add questions') }}</NcButton>
        <NcButton variant="tertiary" @click="$emit('back')">{{ t('learning', 'Back') }}</NcButton>
      </div>
    </div>

    <div v-else-if="loadError" class="training-start">
      <NcNoteCard type="error">{{ loadError }}</NcNoteCard>
      <div class="start-actions">
        <NcButton variant="primary" @click="startTraining">{{ t('learning', 'Retry') }}</NcButton>
        <NcButton variant="tertiary" @click="$emit('back')">{{ t('learning', 'Back') }}</NcButton>
      </div>
    </div>

    <div v-else-if="!showResults" ref="training" class="training-active">
      <NcProgressBar :value="progress" />
      <div class="question-counter">
        {{ t('learning', 'Question {n} of {total}', { n: currentIndex + 1, total: questions.length }) }}
        <span v-if="currentQuestion && currentQuestion.pool_position" class="question-db-id">#{{ currentQuestion.pool_position }}</span>
        <button class="search-toggle-btn" :class="{ active: showQuestionSearch }" @click="showQuestionSearch = !showQuestionSearch" :title="t('learning', 'Search questions')">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        </button>
      </div>
      <div v-if="showQuestionSearch" class="training-search">
        <input
          ref="trainingSearchInput"
          v-model="questionSearchTerm"
          type="text"
          class="nc-input training-search-input"
          :placeholder="t('learning', 'Search by text or #number...')"
          @input="onQuestionSearch"
          @keydown.esc="showQuestionSearch = false; questionSearchTerm = ''"
          @keydown.enter="jumpToFirstResult"
        />
        <ul v-if="questionSearchResults.length > 0" class="training-search-results">
          <li v-for="result in questionSearchResults" :key="result.index" @click="jumpToQuestion(result.index)" tabindex="0" role="button" @keydown.enter="jumpToQuestion(result.index)">
            <span class="result-id">#{{ result.question.pool_position || result.question.id }}</span>
            <span class="result-text">{{ shortPreview(result.question.text) }}</span>
          </li>
        </ul>
        <div v-else-if="questionSearchTerm.length >= 2" class="training-search-empty">
          {{ t('learning', 'No matches') }}
        </div>
      </div>
      <div v-if="currentQuestion" class="question-card">
        <QuestionLanguageSwitcher v-model="questionLanguage" :question="currentQuestion" />
        <!-- #66: intro before answering, then the voice of the chosen option and the dialog after
             it — first in the card, one player, one place (Andre 18.11.: "Mini-Slideshow"). -->
        <QuestionMediaPlayer :question-id="currentQuestion.id"
                             :answered="answered"
                             :reveal="questionMedia"
                             :content-language="effectiveContentLanguage"
                             :answer-correct="answered ? !!isCorrect : null"
                             :selected-answer-ids="mediaSelectedIds"
                             @conceal="questionConcealed = $event" />
        <QuestionConceal :conceal="questionConcealed" :question-key="currentQuestion.id">
          <QuestionScenario :question="currentQuestion" />
          <img v-if="currentQuestion.image_path" :src="questionImageUrl(currentQuestion.id)" :alt="currentQuestion.image_alt || t('learning', 'Diagram for question')" class="question-image" />
          <QuestionText tag="div" class="question-text" :text="currentQuestion.text" />

          <div v-if="isMultiSelect" class="multi-hint">{{ t('learning', 'Select all correct answers') }}</div>
          <!-- #66: the hint, only while the question is still open -->
          <QuestionHint v-if="!answered" :question="currentQuestion" />
          <!-- PBQ block -->
          <div v-if="!answered && isPbq" class="pbq-answer-area">
            <PbqRenderer
              :question="currentQuestion"
              :disabled="submitting"
              @submit="submitPbqAnswer"
              @skip="skipQuestion"
            />
          </div>
          <div v-else-if="answered && isPbq" class="answer-feedback">
            <NcNoteCard :type="verdict.type">
              {{ verdict.text }}
              <template v-if="verdict.type !== 'info'">— {{ pbqPoints }}/{{ pbqMaxPoints }} {{ t('learning', 'points') }}</template>
            </NcNoteCard>
            <NcNoteCard v-if="currentQuestion.explanation" type="info">
              <strong>{{ t('learning', 'Explanation:') }}</strong> <QuestionText class="question-explanation" :text="currentQuestion.explanation" />
            </NcNoteCard>
            <RichFeedbackPanel :rich="richFeedback" />
            <NcNoteCard v-if="currentQuestion.note_visible && currentQuestion.instructor_note" type="info">
              <strong>{{ t('learning', 'Note:') }}</strong> {{ currentQuestion.instructor_note }}
            </NcNoteCard>
            <NcButton variant="primary" wide @click="nextQuestion" class="next-btn">
              {{ currentIndex < questions.length - 1 ? t('learning', 'Next Question \u2192') : t('learning', 'See Results') }}
            </NcButton>
          </div>

          <div v-else-if="!answered && isOpenQuestion" class="open-answer-area">
            <textarea v-model="openAnswer" dir="auto" :placeholder="t('learning', 'Type your answer...')" rows="3" class="nc-input open-textarea" :disabled="submitting"></textarea>
            <NcButton variant="primary" @click="submitOpenAnswer" :disabled="submitting || !openAnswer.trim()">
              {{ t('learning', 'Submit Answer') }}
            </NcButton>
          </div>
          <div v-else-if="!answered" class="answers-grid">
            <template v-if="currentQuestion.answers && currentQuestion.answers.length > 0">
              <template v-if="isMultiSelect">
                <button
                  v-for="answer in currentQuestion.answers"
                  :key="answer.id"
                  @click="toggleMultiAnswer(answer.id)"
                  class="answer-btn"
                  dir="auto"
                  :class="{ 'answer-selected': selectedAnswerIds.includes(answer.id) }"
                  :aria-pressed="selectedAnswerIds.includes(answer.id) ? 'true' : 'false'"
                  :disabled="submitting"
                >{{ answer.text }}</button>
                <div class="multi-submit-area">
                  <NcButton variant="primary" @click="submitMultiAnswer" :disabled="submitting || selectedAnswerIds.length === 0">
                    {{ t('learning', 'Submit Answer') }}
                  </NcButton>
                </div>
              </template>
              <template v-else>
                <button v-for="answer in currentQuestion.answers" :key="answer.id" @click="submitAnswer(answer.id)" class="answer-btn" dir="auto" :aria-pressed="selectedAnswerId === answer.id ? 'true' : 'false'" :disabled="submitting">{{ answer.text }}</button>
              </template>
            </template>
            <div v-else class="no-answers">
              <p>{{ t('learning', 'This question has no answers yet.') }}</p>
              <NcButton variant="secondary" @click="skipQuestion">{{ t('learning', 'Skip') }}</NcButton>
            </div>
          </div>
          <div v-else-if="answered && isOpenQuestion" class="answer-feedback">
            <NcNoteCard :type="verdict.type">{{ verdict.text }}</NcNoteCard>
            <div class="open-answer-review">
              <div class="open-review-row"><strong>{{ t('learning', 'Your answer') }}:</strong> <span dir="auto">{{ lastOpenAnswer }}</span></div>
              <div v-if="displayCorrectAnswerTexts[0]" class="open-review-row"><strong>{{ t('learning', 'Model answer') }}:</strong> <span dir="auto">{{ displayCorrectAnswerTexts[0] || '' }}</span></div>
            </div>
            <NcNoteCard v-if="currentQuestion.explanation" type="info"><strong>{{ t('learning', 'Explanation:') }}</strong> <QuestionText class="question-explanation" :text="currentQuestion.explanation" /></NcNoteCard>
            <RichFeedbackPanel :rich="richFeedback" />
            <NcNoteCard v-if="currentQuestion.note_visible && currentQuestion.instructor_note" type="info">
              <strong>{{ t('learning', 'Note:') }}</strong> {{ currentQuestion.instructor_note }}
            </NcNoteCard>
            <div v-if="aiAvailable" class="ai-explain-row">
              <NcButton v-if="!explainTaskId && !explainText" variant="tertiary" :disabled="explainLoading" @click="requestExplain">
                {{ explainLoading ? t('learning', 'Thinking...') : t('learning', '💡 Explain this') }}
              </NcButton>
              <div v-if="explainText" class="ai-explain-box">{{ explainText }}</div>
              <AiConsentHint v-if="aiConsentRequired" @granted="aiConsentRequired = false; requestExplain()" />
            </div>
            <!-- Fresh-eyes C4: the VirtuProf chat answers with the AI; with AI off the button led nowhere. -->
            <div v-if="isCorrect === false && aiAvailable && virtuProfDockVisible" class="ai-explain-row">
              <NcButton variant="tertiary" size="small" @click="explainViaVirtuProf">
                {{ t('learning', 'Explain via VirtuProf') }}
              </NcButton>
            </div>
            <NcButton variant="primary" wide @click="nextQuestion" class="next-btn">{{ currentIndex < questions.length - 1 ? t('learning', 'Next Question \u2192') : t('learning', 'See Results') }}</NcButton>
          </div>
          <div v-else class="answer-feedback">
            <NcNoteCard :type="verdict.type">{{ verdict.text }}</NcNoteCard>
            <div class="answer-buttons-review">
              <div v-for="answer in currentQuestion.answers" :key="'fb-' + answer.id"
                   class="answer-btn-review"
                   dir="auto"
                   :class="{
                     'answer-user-selected': isMultiSelect ? lastSelectedAnswerIds.includes(answer.id) : lastSelectedAnswerId === answer.id,
                     'answer-correct': isRightOption(answer),
                     'answer-wrong-selected': (isMultiSelect ? lastSelectedAnswerIds.includes(answer.id) : lastSelectedAnswerId === answer.id) && !isRightOption(answer)
                   }">
                <span v-if="isRightOption(answer)" class="answer-mark"><span aria-hidden="true">✓</span><span class="hidden-visually">{{ t('learning', 'Correct answer:') }}</span></span>
                {{ answer.text }}
              </div>
            </div>
            <!-- after a right answer the marked option already says it -->
            <div v-if="isCorrect === false" class="correct-answer">
              <strong>{{ displayCorrectAnswerTexts.length > 1 ? t('learning', 'Correct answers:') : t('learning', 'Correct answer:') }}</strong>
              <span dir="auto">{{ displayCorrectAnswerTexts.join(', ') }}</span>
            </div>
            <NcNoteCard v-if="currentQuestion.explanation" type="info"><strong>{{ t('learning', 'Explanation:') }}</strong> <QuestionText class="question-explanation" :text="currentQuestion.explanation" /></NcNoteCard>
            <RichFeedbackPanel :rich="richFeedback"
                               :answers="currentQuestion.answers || []"
                               :selected-ids="isMultiSelect ? lastSelectedAnswerIds : (lastSelectedAnswerId !== null ? [lastSelectedAnswerId] : [])" />
            <NcNoteCard v-if="currentQuestion.note_visible && currentQuestion.instructor_note" type="info">
              <strong>{{ t('learning', 'Note:') }}</strong> {{ currentQuestion.instructor_note }}
            </NcNoteCard>
            <div v-if="aiAvailable" class="ai-explain-row">
              <NcButton v-if="!explainTaskId && !explainText" variant="tertiary" :disabled="explainLoading" @click="requestExplain">
                {{ explainLoading ? t('learning', 'Thinking...') : t('learning', '💡 Explain this') }}
              </NcButton>
              <div v-if="explainText" class="ai-explain-box">{{ explainText }}</div>
              <AiConsentHint v-if="aiConsentRequired" @granted="aiConsentRequired = false; requestExplain()" />
            </div>
            <!-- Fresh-eyes C4: the VirtuProf chat answers with the AI; with AI off the button led nowhere. -->
            <div v-if="isCorrect === false && aiAvailable && virtuProfDockVisible" class="ai-explain-row">
              <NcButton variant="tertiary" size="small" @click="explainViaVirtuProf">
                {{ t('learning', 'Explain via VirtuProf') }}
              </NcButton>
            </div>
            <NcButton variant="primary" wide @click="nextQuestion" class="next-btn">{{ currentIndex < questions.length - 1 ? t('learning', 'Next Question \u2192') : t('learning', 'See Results') }}</NcButton>
          </div>
        </QuestionConceal>
      </div>
    </div>

    <div v-else class="training-results">
      <h3>{{ t('learning', 'Training Complete!') }}</h3>
      <div v-if="streak.current_streak > 0" class="streak-banner"><span class="streak-flames"><span v-for="i in Math.min(streak.current_streak, 7)" :key="i" class="streak-flame" :style="{ animationDelay: (i * 0.1) + 's' }">&#x1F525;</span></span> {{ t('learning', 'Day {n}!', { n: streak.current_streak }) }}</div>
      <div v-if="results.is_personal_best" class="personal-best-banner">{{ t('learning', 'Personal Best!') }}</div>
      <!-- While a graded exam runs on this pool, the server keeps the score to itself. -->
      <p v-if="scoreWithheld" class="score-withheld" data-test="score-withheld">{{ t('learning', 'The result is not shown while an exam on these questions is running.') }}</p>
      <div v-else class="score-display">
        <div class="score-circle"><span class="score-number" ref="scoreNumber">{{ results.score_percentage }}%</span></div>
        <p>{{ t('learning', '{n} out of {total} correct', { n: results.correct_answers, total: results.total_questions }) }}</p>
        <div v-if="results.improvement && results.improvement !== 0" class="improvement-label" :class="results.improvement > 0 ? 'improvement-up' : 'improvement-down'">
          {{ results.improvement > 0 ? '+' : '' }}{{ results.improvement }}% {{ t('learning', 'vs average') }}
        </div>
      </div>
      <div v-if="earnedXp" class="xp-earned">
        +{{ earnedXp.total }} XP
        <div class="xp-breakdown">{{ t('learning', '{answers} XP für richtige Antworten + {completion} XP für den Abschluss', { answers: earnedXp.answers, completion: earnedXp.completion }) }}</div>
      </div>
      <div class="result-actions">
        <NcButton variant="primary" @click="restartTraining">{{ t('learning', 'Train Again') }}</NcButton>
        <NcButton variant="tertiary" @click="$emit('back')">{{ t('learning', 'Back to Questions') }}</NcButton>
      </div>
      <!-- TRIG-04: Manual "Zusammenfassung erstellen" button -->
      <div class="summary-actions">
        <NcButton
          v-if="!summaryPath"
          variant="secondary"
          :disabled="summaryGenerating"
          @click="generateSummaryNote"
        >
          {{ summaryGenerating ? t('learning', 'Generating summary...') : t('learning', 'Create Summary Note') }}
        </NcButton>
        <div v-if="summaryPath" class="summary-success">
          {{ t('learning', 'Summary saved to {path}', { path: summaryPath }) }}
        </div>
        <div v-if="summaryError" class="summary-error">{{ summaryError }}</div>
        <AiConsentHint v-if="summaryConsentRequired" @granted="summaryConsentRequired = false; generateSummaryNote()" />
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
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent';
import axios from '@nextcloud/axios';
import { generateUrl } from '@nextcloud/router';
import { showError } from '@nextcloud/dialogs';
import { celebratePerfectSession, celebrateStreak, isStreakMilestone } from '../confetti.js';
import { countUp } from '../countUp.js';
import BadgeUnlock from './BadgeUnlock.vue';
import QuestionText from './QuestionText.vue';
import QuestionScenario from './QuestionScenario.vue';
import QuestionHint from './QuestionHint.vue';
import RichFeedbackPanel from './RichFeedbackPanel.vue';
import QuestionMediaPlayer from './QuestionMediaPlayer.vue';
import QuestionConceal from './QuestionConceal.vue';
import { correctIdsFrom, isRightOption } from '../utils/answerReview.js';
import LevelUpOverlay from './LevelUpOverlay.vue';
import PbqRenderer from './PbqRenderer.vue';
import QuestionLanguageSwitcher from './QuestionLanguageSwitcher.vue';
import { useOptionalVirtuProfStore } from '../stores/virtuProfStore.js';
import { stripMarkdown } from '../utils/plainMarkdown.js';
import AiConsentHint from './AiConsentHint.vue';
import { isConsentRefusal } from '../utils/aiConsent.js';
import { modeClosedMessage } from '../utils/modeGate.js';

export default {
  name: 'TrainingMode',
  components: { QuestionText, AiConsentHint, QuestionScenario, QuestionHint, RichFeedbackPanel, QuestionMediaPlayer, QuestionConceal, NcButton, NcNoteCard, NcProgressBar, NcEmptyContent, BadgeUnlock, LevelUpOverlay, PbqRenderer, QuestionLanguageSwitcher },
  props: {
    poolId: { type: Number, required: true },
    courseId: { type: Number, default: null },
    totalQuestions: { type: Number, required: true },
    contentLanguage: { type: String, default: '' },
    initialQuestionType: { type: String, default: null },
    // True when the viewer may add questions to this pool (instructor view, not read-only).
    canManage: { type: Boolean, default: false },
    // GitHub #46: the pool (with the course's filters) holds interactive simulations; only then
    // the "Simulators only" filter makes sense.
    hasSimulatorQuestions: { type: Boolean, default: false },
  },
  emits: ['back', 'manage'],
  data() {
    return {
      session: null, questions: [], currentIndex: 0, answered: false, submitting: false,
      isCorrect: false, correctAnswerText: '', correctAnswerTexts: [], correctAnswerIds: [],
      pbqPoints: 0, pbqMaxPoints: 1,
      selectedAnswerId: null,
      selectedAnswerIds: [],
      lastSelectedAnswerId: null,
      lastSelectedAnswerIds: [],
      openAnswer: '',
      lastOpenAnswer: '',
      showResults: false, results: null, starting: false, loadError: null,
      streak: { current_streak: 0, longest_streak: 0, is_active_today: false },
      newBadges: [],
      levelBefore: 0,
      levelAfter: 0,
      // AI explain
      aiAvailable: false,
      explainLoading: false,
      explainTaskId: null,
      explainText: '',
      aiConsentRequired: false,
      summaryConsentRequired: false,
      explainPollTimer: null,
      questionLanguage: this.contentLanguage || '',
      activeQuestionType: this.initialQuestionType || null,
      // TRIG-02 / TRIG-04: wrong answer tracking + summary generation
      wrongAnswersOnPool: 0,
      summaryGenerating: false,
      summaryPath: null,
      summaryError: null,
      // Question search within pool
      showQuestionSearch: false,
      questionSearchTerm: '',
      questionSearchResults: [],
      // Feedback per answered question id (audit #42): the server accepts one answer per question,
      // so a jump back shows the stored result instead of an answer form it would refuse.
      answeredFeedback: {},
      // XP booked while answering; the completion adds its own on top.
      answerXp: 0,
      // #66: rich_feedback of the answer response (feedback per option, background, takeaway)
      richFeedback: null,
      // #66: question_media of the answer response (dialog tracks with grant, cues)
      questionMedia: null,
      // #66: the player asks to keep the question hidden until its spoken intro has been heard
      questionConcealed: false,
    };
  },
  mounted() {
    this.checkAiAvailable();
    this.emitVirtuProf('training-first-start');
  },
  watch: {
    // each question begins at the top of the screen: below the course header, the verdict and the
    // next step (rating, next question) were out of view after every answer
    questionOnScreen: {
      flush: 'post',
      handler(key) {
        if (key) this.$refs.training?.scrollIntoView?.({ block: 'start' })
      },
    },
    // before the answer the page can be too short to scroll that far
    answered: {
      flush: 'post',
      handler(answered) {
        if (answered) this.$refs.training?.scrollIntoView?.({ block: 'start' })
      },
    },
    showQuestionSearch(val) {
      if (val) {
        this.$nextTick(() => this.$refs.trainingSearchInput?.focus());
      }
    },
    contentLanguage(newLang, oldLang) {
      if (!this.questionLanguage || this.questionLanguage === oldLang) {
        this.questionLanguage = newLang || '';
      }
    },
    questionLanguage() {
      this.refreshQuestionsForLanguage();
    },
    currentQuestion: {
      handler(q) {
        if (!q) return;
        const ctx = {
          questionText: q.text || '',
          answers: (q.answers || []).map(a => a.text || a),
          correctAnswerIndex: this.getCorrectAnswerIndex(q),
          explanation: q.explanation || null,
          questionId: q.id || null,
        };
        // Include PBQ-specific data for VirtuProf simulator guidance
        if (q.question_type === 'pbq') {
          ctx.questionType = 'pbq';
          ctx.pbqSubtype = q.pbq_subtype || null;
          try {
            ctx.pbqConfig = typeof q.pbq_config === 'string' ? JSON.parse(q.pbq_config) : (q.pbq_config || null);
          } catch { ctx.pbqConfig = null; }
        }
        useOptionalVirtuProfStore()?.updateContext({
          poolId: this.poolId,
          // GitHub #40: VirtuProf merges contexts, so a null here wiped the course a pool opened
          // from a course carries (App.vue); the question then went to the admin inbox.
          ...(this.courseId ? { courseId: this.courseId } : {}),
          questionContext: ctx,
        });
      },
      immediate: true,
    },
  },
  computed: {
    // GitHub #104: "Explain via VirtuProf" hands the question to the assistant; without it on
    // the page (switched off by the admin or the user) the button would do nothing.
    virtuProfDockVisible() {
      return useOptionalVirtuProfStore()?.dockVisible !== false;
    },
    scoreWithheld() {
      return !!this.results && this.results.score_percentage === null;
    },
    // The account got XP per correct answer and again for finishing the round. Withheld with the
    // score (xp_earned null): the answer part alone would tell how many answers were right.
    earnedXp() {
      const completion = this.results?.xp_earned ?? null;
      if (completion === null) return null;
      const total = this.answerXp + completion;
      return total > 0 ? { answers: this.answerXp, completion, total } : null;
    },
    currentQuestion() { return this.questions[this.currentIndex] || null; },
    // #66: the chosen answers, for the spoken explanation of each
    mediaSelectedIds() {
      if (this.isMultiSelect) return this.lastSelectedAnswerIds;
      return this.lastSelectedAnswerId !== null ? [this.lastSelectedAnswerId] : [];
    },
    // While a graded exam runs on the pool, the server records the answer and keeps the verdict:
    // no verdict is not "incorrect".
    verdict() {
      if (this.isCorrect === true) return { type: 'success', text: t('learning', 'Correct!') }
      if (this.isCorrect === false) return { type: 'error', text: t('learning', 'Incorrect') }
      return { type: 'info', text: t('learning', 'Correct answer hidden during active exam') }
    },
    questionOnScreen() {
      return !this.showResults && this.currentQuestion ? `${this.currentIndex}:${this.currentQuestion.id}` : ''
    },
    progress() { return this.questions.length > 0 ? ((this.currentIndex + 1) / this.questions.length) * 100 : 0; },
    isMultiSelect() { return this.currentQuestion && this.currentQuestion.question_type === 'multi'; },
    isOpenQuestion() { return this.currentQuestion && this.currentQuestion.question_type === 'open'; },
    isPbq() { return this.currentQuestion && this.currentQuestion.question_type === 'pbq'; },
    effectiveContentLanguage() { return this.questionLanguage || ''; },
    displayCorrectAnswerTexts() {
      if (this.currentQuestion && Array.isArray(this.currentQuestion.answers)) {
        const texts = this.currentQuestion.answers
          .filter(answer => answer.is_correct)
          .map(answer => answer.text)
          .filter(Boolean);
        if (texts.length > 0) {
          return texts;
        }
      }
      return Array.isArray(this.correctAnswerTexts) ? this.correctAnswerTexts.filter(Boolean) : [];
    },
  },
  beforeUnmount() {
    // Leaving the training during an AI explanation kept polling every 1.5 s (audit #106).
    clearInterval(this.explainPollTimer);
    this.explainPollTimer = null;
    useOptionalVirtuProfStore()?.updateContext({ questionContext: null });
  },
  methods: {
    // the session summary lists questions in one short line: their words, without Markdown markers
    shortPreview(text) {
      const plain = stripMarkdown(text);
      return plain.length > 80 ? plain.substring(0, 80) + '...' : plain;
    },
    // The review marks the right options from the answer response: is_correct never reaches a learner.
    isRightOption(answer) {
      return isRightOption(answer, this.correctAnswerIds);
    },
    getCorrectAnswerIndex(q) {
      if (!q || !q.answers) return null;
      const idx = q.answers.findIndex(a => a.is_correct || a.correct);
      return idx >= 0 ? idx : null;
    },
    onQuestionSearch() {
      const term = this.questionSearchTerm.trim().toLowerCase();
      if (term.length < 2) {
        this.questionSearchResults = [];
        return;
      }
      const isNumeric = /^#?\d+$/.test(term);
      const num = parseInt(term.replace('#', ''), 10);
      this.questionSearchResults = this.questions
        .map((q, index) => ({ question: q, index }))
        .filter(({ question }) => {
          if (isNumeric) {
            return (question.pool_position || question.id) === num
              || question.text.toLowerCase().includes(term.replace('#', ''));
          }
          return question.text.toLowerCase().includes(term);
        })
        .slice(0, 10);
    },
    // Clears everything that belongs to the question on screen: the explanation of the previous
    // question must never appear under the next one (audit #42).
    resetQuestionState() {
      clearInterval(this.explainPollTimer);
      this.explainPollTimer = null;
      this.explainTaskId = null; this.explainText = ''; this.explainLoading = false;
      this.aiConsentRequired = false;
      this.answered = false;
      this.isCorrect = false;
      this.correctAnswerTexts = [];
      this.correctAnswerIds = [];
      this.selectedAnswerIds = [];
      this.selectedAnswerId = null;
      this.lastSelectedAnswerId = null;
      this.lastSelectedAnswerIds = [];
      this.openAnswer = '';
      this.lastOpenAnswer = '';
      this.pbqPoints = 0; this.pbqMaxPoints = 1;
      this.richFeedback = null;
      this.questionMedia = null;
    },
    rememberFeedback() {
      if (!this.currentQuestion) return;
      this.answeredFeedback = {
        ...this.answeredFeedback,
        [this.currentQuestion.id]: {
          isCorrect: this.isCorrect,
          correctAnswerTexts: this.correctAnswerTexts.slice(),
          correctAnswerIds: this.correctAnswerIds.slice(),
          pbqPoints: this.pbqPoints,
          pbqMaxPoints: this.pbqMaxPoints,
          selectedAnswerId: this.selectedAnswerId,
          lastSelectedAnswerId: this.lastSelectedAnswerId,
          lastSelectedAnswerIds: this.lastSelectedAnswerIds.slice(),
          lastOpenAnswer: this.lastOpenAnswer,
          richFeedback: this.richFeedback,
          questionMedia: this.questionMedia,
        },
      };
    },
    showQuestionAt(index) {
      this.resetQuestionState();
      this.currentIndex = index;
      const stored = this.questions[index] ? this.answeredFeedback[this.questions[index].id] : null;
      if (stored) {
        this.isCorrect = stored.isCorrect;
        this.correctAnswerTexts = stored.correctAnswerTexts.slice();
        this.correctAnswerIds = (stored.correctAnswerIds || []).slice();
        this.pbqPoints = stored.pbqPoints;
        this.pbqMaxPoints = stored.pbqMaxPoints;
        this.selectedAnswerId = stored.selectedAnswerId;
        this.lastSelectedAnswerId = stored.lastSelectedAnswerId;
        this.lastSelectedAnswerIds = stored.lastSelectedAnswerIds.slice();
        this.lastOpenAnswer = stored.lastOpenAnswer;
        this.richFeedback = stored.richFeedback ?? null;
        this.questionMedia = stored.questionMedia ?? null;
        this.answered = true;
      }
    },
    jumpToQuestion(index) {
      this.showQuestionAt(index);
      this.showQuestionSearch = false;
      this.questionSearchTerm = '';
      this.questionSearchResults = [];
    },
    jumpToFirstResult() {
      if (this.questionSearchResults.length > 0) {
        this.jumpToQuestion(this.questionSearchResults[0].index);
      }
    },
    emitVirtuProf(triggerId, context = {}) {
      useOptionalVirtuProfStore()?.trigger(triggerId, context);
    },
    explainViaVirtuProf() {
      if (!this.currentQuestion) return;
      useOptionalVirtuProfStore()?.explainLastQuestion({
        questionText: this.currentQuestion.text,
        correctAnswer: this.displayCorrectAnswerTexts.join(', '),
        poolId: this.poolId,
        courseId: this.courseId,
        questionId: this.currentQuestion.id,
      });
    },
    badgeDisplayName(badge) {
      return badge?.badge_name || badge?.name || badge?.title || t('learning', 'New badge');
    },
    emitBadgeTrigger(badges) {
      if (Array.isArray(badges) && badges.length > 0) {
        this.emitVirtuProf('badge-earned', { badgeName: this.badgeDisplayName(badges[0]) });
      }
    },
    requestPayload(payload = {}) {
      const basePayload = this.courseId ? { ...payload, courseId: this.courseId } : payload;
      return this.effectiveContentLanguage ? { ...basePayload, lang: this.effectiveContentLanguage } : basePayload;
    },
    buildStatusParams(includeQuestions = false) {
      const params = {};
      if (this.effectiveContentLanguage) {
        params.lang = this.effectiveContentLanguage;
      }
      if (includeQuestions) {
        params.includeQuestions = true;
      }
      return params;
    },
    mergeFutureQuestions(translatedQuestions) {
      if (!Array.isArray(translatedQuestions) || translatedQuestions.length === 0) {
        return this.questions;
      }
      return translatedQuestions;
    },
    async refreshQuestionsForLanguage() {
      if (!this.session || this.showResults) {
        return;
      }
      try {
        const response = await axios.get(
          generateUrl('/apps/learning/api/training/session/' + this.session),
          { params: this.buildStatusParams(true) }
        );
        if (Array.isArray(response.data?.questions)) {
          this.questions = this.mergeFutureQuestions(response.data.questions);
          this.correctAnswerTexts = this.displayCorrectAnswerTexts;
        }
      } catch (error) {
        // Language refresh is best-effort only.
      }
    },
    questionImageUrl(id) {
      return generateUrl('/apps/learning/api/questions/' + id + '/image');
    },
    async startTraining() {
      this.starting = true; this.loadError = null;
      // The overlay now reacts on mount (audit #102): a new session must not show the last level-up again.
      this.levelBefore = 0; this.levelAfter = 0;
      try {
        const payload = { poolId: this.poolId };
        if (this.activeQuestionType) { payload.questionType = this.activeQuestionType; }
        const response = await axios.post(generateUrl('/apps/learning/api/training/start'), this.requestPayload(payload));
        this.session = response.data.session_id; this.questions = response.data.questions;
        this.answeredFeedback = {};
        this.answerXp = 0;
      } catch (error) { this.loadError = modeClosedMessage(error) || error.response?.data?.error || t('learning', 'Failed to start training.'); }
      finally { this.starting = false; }
    },
    toggleMultiAnswer(answerId) {
      const idx = this.selectedAnswerIds.indexOf(answerId);
      if (idx >= 0) {
        this.selectedAnswerIds.splice(idx, 1);
      } else {
        this.selectedAnswerIds.push(answerId);
      }
    },
    async submitPbqAnswer(pbqAnswers) {
      this.submitting = true;
      try {
        const response = await axios.post(generateUrl('/apps/learning/api/training/answer'), {
          sessionId: this.session,
          questionId: this.currentQuestion.id,
          pbqAnswers,
          ...(this.effectiveContentLanguage ? { lang: this.effectiveContentLanguage } : {}),
        });
        this.isCorrect = response.data.is_correct;
        this.answerXp += response.data.xp_earned || 0;
        this.pbqPoints = response.data.pbq_points ?? 0;
        this.pbqMaxPoints = response.data.pbq_max_points ?? 1;
        this.correctAnswerTexts = [];
        this.richFeedback = response.data.rich_feedback ?? null;
        this.questionMedia = response.data.question_media ?? null;
        this.answered = true;
        this.rememberFeedback();
      } catch (error) { showError(t('learning', 'Failed to submit answer')); }
      finally { this.submitting = false; }
    },
    async submitOpenAnswer() {
      this.submitting = true;
      this.lastOpenAnswer = this.openAnswer;
      try {
        const response = await axios.post(generateUrl('/apps/learning/api/training/answer'), {
          sessionId: this.session,
          questionId: this.currentQuestion.id,
          answerText: this.openAnswer,
          ...(this.effectiveContentLanguage ? { lang: this.effectiveContentLanguage } : {}),
        });
        this.isCorrect = response.data.is_correct;
        this.answerXp += response.data.xp_earned || 0;
        this.correctAnswerTexts = [response.data.correct_answer_text || ''];
        this.richFeedback = response.data.rich_feedback ?? null;
        this.questionMedia = response.data.question_media ?? null;
        this.answered = true;
        this.rememberFeedback();
      } catch (error) { showError(t('learning', 'Failed to submit answer')); }
      finally { this.submitting = false; }
    },
    async submitMultiAnswer() {
      this.submitting = true;
      this.lastSelectedAnswerIds = this.selectedAnswerIds.slice();
      try {
        const response = await axios.post(generateUrl('/apps/learning/api/training/answer'), {
          sessionId: this.session,
          questionId: this.currentQuestion.id,
          answerIds: this.selectedAnswerIds,
          ...(this.effectiveContentLanguage ? { lang: this.effectiveContentLanguage } : {}),
        });
        this.isCorrect = response.data.is_correct;
        this.answerXp += response.data.xp_earned || 0;
        this.correctAnswerTexts = response.data.correct_answer_texts || [response.data.correct_answer_text || ''];
        this.correctAnswerIds = correctIdsFrom(response.data);
        this.richFeedback = response.data.rich_feedback ?? null;
        this.questionMedia = response.data.question_media ?? null;
        this.answered = true;
        this.rememberFeedback();
      } catch (error) { showError(t('learning', 'Failed to submit answer')); }
      finally { this.submitting = false; }
    },
    async submitAnswer(answerId) {
      this.selectedAnswerId = answerId;
      this.lastSelectedAnswerId = answerId;
      this.submitting = true;
      try {
        const response = await axios.post(generateUrl('/apps/learning/api/training/answer'), {
          sessionId: this.session,
          questionId: this.currentQuestion.id,
          answerId: answerId,
          ...(this.effectiveContentLanguage ? { lang: this.effectiveContentLanguage } : {}),
        });
        this.isCorrect = response.data.is_correct;
        this.answerXp += response.data.xp_earned || 0;
        this.correctAnswerTexts = response.data.correct_answer_texts || [response.data.correct_answer_text || ''];
        this.correctAnswerIds = correctIdsFrom(response.data);
        this.richFeedback = response.data.rich_feedback ?? null;
        this.questionMedia = response.data.question_media ?? null;
        this.answered = true;
        this.rememberFeedback();
        // TRIG-02: Check if 5+ wrong answers on this pool → offer summary
        if (!this.isCorrect && response.data.wrong_answers_on_pool >= 5) {
          this.wrongAnswersOnPool = response.data.wrong_answers_on_pool;
          this.emitVirtuProf('suggest-summary', { poolId: this.poolId });
        }
      } catch (error) { showError(t('learning', 'Failed to submit answer')); }
      finally { this.submitting = false; }
    },
    async checkAiAvailable() {
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/ai/available'));
        this.aiAvailable = !!r.data.available;
      } catch (e) { this.aiAvailable = false; }
    },
    async requestExplain() {
      if (!this.currentQuestion) return;
      this.explainLoading = true;
      this.explainText = '';
      this.aiConsentRequired = false;
      this.explainTaskId = null;
      clearInterval(this.explainPollTimer);
      try {
        const payload = { questionId: this.currentQuestion.id };
        if (this.isOpenQuestion) payload.answerText = this.lastOpenAnswer;
        else if (this.isMultiSelect) payload.selectedAnswerIds = this.lastSelectedAnswerIds;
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
            this.explainText = r.data.output || t('learning', 'No explanation available');
            this.explainLoading = false;
          } else if (r.data.status === 'failed') {
            clearInterval(this.explainPollTimer);
            // A kept task id hid the explain button for good; clearing it allows a retry.
            this.explainTaskId = null;
            this.explainLoading = false;
          }
        } catch (e) {
          clearInterval(this.explainPollTimer);
          this.explainTaskId = null;
          this.explainLoading = false;
        }
      }, 1500);
    },
    async nextQuestion() {
      if (this.currentIndex < this.questions.length - 1) {
        this.showQuestionAt(this.currentIndex + 1);
      } else {
        clearInterval(this.explainPollTimer);
        this.explainTaskId = null; this.explainText = ''; this.explainLoading = false;
        await this.completeSession();
      }
    },
    async completeSession() {
      try {
        const response = await axios.post(generateUrl('/apps/learning/api/training/complete'), this.requestPayload({ sessionId: this.session }));
        this.results = response.data; this.showResults = true;
        if (this.results.score_percentage === 100) { celebratePerfectSession(); }
        const oldStreak = this.streak.current_streak;
        await this.fetchStreak();
        if (this.streak.current_streak > 0 && isStreakMilestone(this.streak.current_streak) && this.streak.current_streak > oldStreak) {
          celebrateStreak(this.streak.current_streak);
          this.emitVirtuProf('streak-milestone', { days: this.streak.current_streak });
        }
        // Animate score count-up
        this.$nextTick(() => {
          if (this.$refs.scoreNumber && !this.scoreWithheld) {
            countUp(this.$refs.scoreNumber, this.results.score_percentage, 1200, '%');
          }
        });
        // Level-up detection
        if (response.data.level_before && response.data.level_after) {
          this.levelBefore = response.data.level_before;
          this.levelAfter = response.data.level_after;
        }
        // Show badge unlocks
        if (response.data.newly_earned_badges && response.data.newly_earned_badges.length > 0) {
          this.newBadges = response.data.newly_earned_badges;
          this.emitBadgeTrigger(response.data.newly_earned_badges);
        }
      } catch (error) { showError(t('learning', 'Failed to complete session')); }
    },
    async fetchStreak() {
      try {
        const r = await axios.get(generateUrl('/apps/learning/api/streak'));
        this.streak = r.data;
      } catch (e) { /* streak is optional */ }
    },
    skipQuestion() {
      if (this.currentIndex < this.questions.length - 1) {
        this.showQuestionAt(this.currentIndex + 1);
      } else {
        this.completeSession();
      }
    },
    restartTraining() {
      this.session = null; this.questions = []; this.currentIndex = 0; this.answered = false;
      this.answeredFeedback = {};
      this.showResults = false; this.results = null; this.loadError = null;
      this.selectedAnswerIds = [];
      this.selectedAnswerId = null;
      this.lastSelectedAnswerId = null;
      this.lastSelectedAnswerIds = [];
      this.openAnswer = '';
      this.lastOpenAnswer = '';
      // Reset summary state
      this.summaryPath = null;
      this.summaryError = null;
      this.summaryGenerating = false;
      this.wrongAnswersOnPool = 0;
      this.startTraining();
    },
    // TRIG-04: Manual "Zusammenfassung erstellen" — calls POST /api/notes/generate
    async generateSummaryNote() {
      this.summaryGenerating = true;
      this.summaryError = null;
      this.summaryConsentRequired = false;
      this.summaryPath = null;
      try {
        const r = await axios.post(generateUrl('/apps/learning/api/notes/generate'), {
          pool_id: this.poolId,
          course_id: this.courseId || null,
        });
        this.summaryPath = r.data.path || null;
      } catch (e) {
        if (isConsentRefusal(e)) {
          this.summaryConsentRequired = true;
        } else {
          this.summaryError = e.response?.data?.error || t('learning', 'Summary generation failed');
        }
      } finally {
        this.summaryGenerating = false;
      }
    },
  }
};
</script>

<style scoped>
/* #66: explanations are authored with paragraphs (\n); keep them. */
.question-explanation { white-space: pre-line; }
.training-mode { max-width: 900px; margin: 0 auto; }
.training-start { text-align: center; padding: 80px 20px; }
.training-start h3 { font-size: 28px; margin-bottom: 12px; font-weight: 700; color: var(--color-main-text); }
.training-start p { font-size: 16px; color: var(--color-text-maxcontrast); margin-bottom: 28px; }
.training-start-controls { display: flex; flex-direction: column; align-items: center; gap: 32px; margin-top: 12px; }
.question-type-filter { display: inline-flex; gap: 4px; padding: 4px; background: var(--color-background-dark); border-radius: 22px; }
.filter-pill { display: inline-flex; align-items: center; gap: 6px; padding: 10px 20px; border: none; border-radius: 18px; font-size: 14px; font-weight: 500; cursor: pointer; transition: all 0.2s ease; background: transparent; color: var(--color-text-maxcontrast); }
.filter-pill:hover { color: var(--color-main-text); background: var(--color-background-hover); }
.filter-pill.active { background: var(--color-primary); color: var(--color-primary-text); box-shadow: 0 2px 6px rgba(0, 0, 0, 0.15); }
.filter-pill-icon { font-size: 16px; line-height: 1; }
.start-actions { display: flex; justify-content: center; gap: 24px; flex-wrap: wrap; }
.question-counter { text-align: center; font-size: 14px; color: var(--color-text-maxcontrast); margin: 12px 0 28px; font-weight: 500; display: flex; justify-content: center; align-items: center; gap: 8px; }
/* Persona sweep C9b: opacity 0.6 took the position number to 2.3:1 (light) and 3.0:1 (dark); maxcontrast alone keeps 4.5:1. */
.question-db-id { font-size: 11px; font-weight: 400; color: var(--color-text-maxcontrast); font-family: monospace; background: var(--color-background-hover); padding: 1px 5px; border-radius: 4px; }
.search-toggle-btn { background: none; border: none; cursor: pointer; padding: 2px 6px; border-radius: 4px; color: var(--color-text-maxcontrast); transition: all 0.15s; }
.search-toggle-btn:hover, .search-toggle-btn.active { color: var(--color-primary); background: var(--color-primary-element-light); }
.training-search { max-width: 500px; margin: 0 auto 16px; position: relative; }
.training-search-input { width: 100%; padding: 8px 12px; border-radius: 8px; font-size: 14px; }
.training-search-results { list-style: none; margin: 4px 0 0; padding: 0; background: var(--color-main-background); border: 1px solid var(--color-border); border-radius: 8px; max-height: 240px; overflow-y: auto; box-shadow: 0 4px 12px rgba(0,0,0,0.1); }
.training-search-results li { display: flex; align-items: center; gap: 8px; padding: 8px 12px; cursor: pointer; border-bottom: 1px solid var(--color-border-dark); }
.training-search-results li:last-child { border-bottom: none; }
.training-search-results li:hover { background: var(--color-background-hover); }
.training-search-results .result-id { font-family: monospace; font-size: 12px; color: var(--color-text-maxcontrast); flex-shrink: 0; }
.training-search-results .result-text { font-size: 13px; color: var(--color-main-text); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.training-search-empty { text-align: center; padding: 12px; color: var(--color-text-maxcontrast); font-size: 13px; }
.training-active { max-width: 740px; margin: 0 auto; }
.training-active:has(.pbq-renderer) { max-width: 100%; }
.question-card { position: relative; background: var(--color-main-background); border: 1px solid var(--color-border); border-radius: 16px; padding: 60px 32px 32px; box-shadow: 0 2px 12px rgba(0,0,0,0.04); }
.question-image { max-width: 100%; max-height: 240px; border-radius: 12px; border: 1px solid var(--color-border); margin-bottom: 16px; object-fit: contain; display: block; }
.question-text { font-size: 20px; font-weight: 500; margin-bottom: 28px; line-height: 1.6; color: var(--color-main-text); }
.multi-hint { text-align: center; font-size: 14px; font-weight: 600; color: var(--color-primary-element); margin-bottom: 16px; padding: 8px; background: color-mix(in srgb, var(--color-primary-element) 8%, transparent); border-radius: 8px; }
.answers-grid { display: flex; flex-direction: column; gap: 10px; }
.answer-btn { padding: 16px 20px; border: 2px solid var(--color-border); border-radius: 12px; background: var(--color-main-background); cursor: pointer; text-align: start; font-size: 15px; transition: all 0.15s; min-height: 56px; line-height: 1.5; color: var(--color-main-text); }
.answer-btn:hover:not(:disabled) { border-color: var(--color-primary-element); background: var(--color-primary-element-light); transform: translateY(-1px); box-shadow: 0 2px 8px rgba(0,0,0,0.08); }
.answer-btn:disabled { opacity: 0.7; cursor: wait; }
.answer-btn.answer-selected { border-color: var(--color-primary-element); background: color-mix(in srgb, var(--color-primary-element) 12%, var(--color-main-background)); color: var(--color-primary-element); font-weight: 600; }
.multi-submit-area { text-align: center; margin-top: 8px; }
.no-answers { text-align: center; padding: 20px; color: var(--color-text-maxcontrast); }
.open-answer-area { display: flex; flex-direction: column; gap: 12px; align-items: center; }
.open-textarea { width: 100%; padding: 14px; font-size: 15px; border: 2px solid var(--color-border); border-radius: 12px; resize: vertical; min-height: 80px; box-sizing: border-box; }
.open-textarea:focus { border-color: var(--color-primary-element); outline: none; }
.open-answer-review { display: flex; flex-direction: column; gap: 8px; margin-bottom: 12px; }
.open-review-row { padding: 10px 14px; border-radius: 8px; background: var(--color-background-hover); font-size: 14px; line-height: 1.5; }
.no-answers p { margin-bottom: 12px; }
.answer-feedback { margin-top: 28px; }
.correct-answer { padding: 14px 18px; background: var(--color-background-hover); border-radius: 10px; margin-bottom: 12px; font-size: 14px; line-height: 1.5; color: var(--color-main-text); }
.training-active { scroll-margin-top: 12px; }
.next-btn { margin-top: 20px; }
.ai-explain-row { margin: 10px 0; }
.ai-explain-box { background: color-mix(in srgb, var(--color-primary-element) 8%, transparent); border-inline-start: 3px solid var(--color-primary-element); border-radius: var(--border-radius); padding: 10px 14px; font-size: 0.92em; color: var(--color-main-text); line-height: 1.5; }
.training-results { text-align: center; padding: 60px 20px; }
.training-results h3 { font-size: 32px; margin-bottom: 36px; font-weight: 700; color: var(--color-main-text); }
.score-display { margin-bottom: 36px; }
.score-withheld { margin: 0 auto 36px; max-width: 480px; font-size: 16px; color: var(--color-text-maxcontrast); }
.score-circle { width: 180px; height: 180px; border-radius: 50%; background: var(--color-primary-element); color: var(--color-primary-element-text); display: flex; align-items: center; justify-content: center; margin: 0 auto 20px; box-shadow: 0 8px 24px rgba(0,100,180,0.3); }
.score-number { font-size: 48px; font-weight: 700; }
.score-display p { font-size: 16px; color: var(--color-text-maxcontrast); }
.result-actions { display: flex; justify-content: center; gap: 14px; flex-wrap: wrap; }
.summary-actions { margin-top: 20px; display: flex; flex-direction: column; align-items: center; gap: 8px; }
.summary-success { font-size: 14px; color: var(--color-success-text); padding: 8px 14px; background: color-mix(in srgb, var(--color-success) 10%, transparent); border-radius: 8px; }
.summary-error { font-size: 13px; color: var(--color-error-text); }
@media (max-width: 768px) {
  .training-start { padding: 40px 16px; }
  .question-card { padding: 56px 20px 20px; border-radius: 12px; }
  .question-text { font-size: 17px; }
  .answers-grid { gap: 8px; }
  .score-circle { width: 140px; height: 140px; }
  .score-number { font-size: 36px; }
}
.answer-buttons-review { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 8px; margin-bottom: 12px; }
.answer-btn-review { padding: 12px 16px; border: 2px solid var(--color-border); border-radius: 12px; font-size: 14px; color: var(--color-main-text); background: var(--color-main-background); text-align: start; }
.answer-btn-review.answer-correct { border-color: var(--color-success); background: color-mix(in srgb, var(--color-success) 10%, var(--color-main-background)); }
.answer-btn-review.answer-user-selected { border-color: var(--color-primary-element); }
/* not by colour alone, and the green of a right choice wins over the blue of the chosen one */
.answer-mark { margin-inline-end: 6px; font-weight: 700; color: var(--color-success-text, var(--color-main-text)); }
.answer-btn-review.answer-correct.answer-user-selected { border-color: var(--color-success); }
.answer-btn-review.answer-wrong-selected { border-color: var(--color-error); background: color-mix(in srgb, var(--color-error) 10%, var(--color-main-background)); }
.streak-banner { font-size: 24px; font-weight: 700; color: var(--color-warning-text); margin-bottom: 16px; text-align: center; text-shadow: 0 0 16px color-mix(in srgb, var(--color-warning) 25%, transparent); }
.streak-flames { display: inline-flex; gap: 1px; }
.streak-flame { display: inline-block; animation: flame-dance 0.8s ease-in-out infinite alternate; }
@keyframes flame-dance { 0% { transform: translateY(0) scale(1); } 100% { transform: translateY(-2px) scale(1.15); } }
@media (prefers-reduced-motion: reduce) { .streak-flame { animation: none; } }
.personal-best-banner { font-size: 20px; font-weight: 700; color: var(--color-success-text); margin-bottom: 12px; text-align: center; animation: pbPulse 1s ease-in-out 2; }
@keyframes pbPulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.1); } }
.improvement-label { font-size: 14px; font-weight: 600; margin-top: 8px; }
.improvement-up { color: var(--color-success-text); }
.improvement-down { color: var(--color-text-maxcontrast); }
.xp-breakdown { font-size: 14px; font-weight: 400; color: var(--color-main-text); }
.xp-earned { font-size: 22px; font-weight: 700; color: var(--color-primary-element); margin-bottom: 24px; text-align: center; animation: xpFadeIn 0.5s ease-out 0.5s both; }
@keyframes xpFadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }

@media (prefers-reduced-motion: reduce) {
  .answer-btn,
  .streak-flame,
  .personal-best-banner,
  .xp-earned {
    animation: none;
    transition: none;
  }
  .personal-best-banner { animation: none; }
  .xp-earned { animation: none; }
}
/* the band at the top is for the language switch; without one it only pushed the card down */
.question-card:not(:has(.question-language-switcher)) { padding-top: 24px; }
</style>
