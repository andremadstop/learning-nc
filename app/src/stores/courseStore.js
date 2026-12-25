import { defineStore, getActivePinia } from 'pinia'

export const useCourseStore = defineStore('course', {
  state: () => ({
    currentCourseId: null,
    currentTab: null,
  }),
  actions: {
    setTab(tabId) {
      this.currentTab = tabId
    },
    setCourse(courseId) {
      this.currentCourseId = courseId
    },
  },
})

export function useOptionalCourseStore() {
  const pinia = getActivePinia()
  return pinia ? useCourseStore(pinia) : null
}
