import { defineStore, getActivePinia } from 'pinia'

export const useVirtuProfStore = defineStore('virtuProf', {
  state: () => ({
    pendingTrigger: null,
    context: null,
    examMode: false,
    refreshDuelInvites: 0,
    explainQuestion: null,
    guidePayload: null,
    voiceSettingsPayload: null,
    voiceSettingsVersion: 0,
    // GitHub #104 (App.vue keeps them in step): whether the assistant is on the page for this
    // user (admin switch and own choice), and whether the admin offers it at all. Views that
    // hand work to the assistant hide those entry points when it is not there to take them.
    dockVisible: true,
    assistantAvailable: true,
    // GitHub #104: the settings page deleted the chat history; the docked assistant clears its copy
    chatHistoryCleared: 0,
  }),
  actions: {
    clearedChatHistory() {
      this.chatHistoryCleared += 1
    },
    setAvailability({ dockVisible, assistantAvailable } = {}) {
      this.dockVisible = dockVisible !== false
      this.assistantAvailable = assistantAvailable !== false
    },
    trigger(type, payload = {}) {
      this.pendingTrigger = { type, payload, ts: Date.now() }
    },
    updateContext(ctx = {}) {
      this.context = ctx
    },
    setExamMode(active) {
      this.examMode = !!active
    },
    refreshInvites() {
      this.refreshDuelInvites += 1
    },
    explainLastQuestion(data = {}) {
      this.explainQuestion = { ...data, ts: Date.now() }
    },
    guide(payload = {}) {
      this.guidePayload = { ...payload, ts: Date.now() }
    },
    voiceSettingsChanged(payload = {}) {
      this.voiceSettingsPayload = { ...payload }
      this.voiceSettingsVersion += 1
    },
    consumeTrigger() {
      this.pendingTrigger = null
    },
    consumeExplain() {
      this.explainQuestion = null
    },
    consumeGuide() {
      this.guidePayload = null
    },
  },
})

export function useOptionalVirtuProfStore() {
  const pinia = getActivePinia()
  return pinia ? useVirtuProfStore(pinia) : null
}
