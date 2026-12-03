import { defineStore } from 'pinia'
import * as authService from '../services/auth'
import { readStoredUser, TOKEN_KEY, USER_KEY } from '../services/storage'

export const useAuthStore = defineStore('auth', {
  state: () => ({
    token: localStorage.getItem(TOKEN_KEY) || '',
    user: readStoredUser(),
    initialized: false,
    loading: false,
  }),

  getters: {
    isAuthenticated: (state) => Boolean(state.token),
    displayName: (state) => state.user?.name || state.user?.email || 'Account',
  },

  actions: {
    setSession(payload) {
      const token = payload?.token || ''
      const user = payload?.user || null
      this.token = token
      this.user = user

      if (token) {
        localStorage.setItem(TOKEN_KEY, token)
      } else {
        localStorage.removeItem(TOKEN_KEY)
      }

      if (user) {
        localStorage.setItem(USER_KEY, JSON.stringify(user))
      } else {
        localStorage.removeItem(USER_KEY)
      }
    },

    clearSession() {
      this.token = ''
      this.user = null
      localStorage.removeItem(TOKEN_KEY)
      localStorage.removeItem(USER_KEY)
    },

    async initialize() {
      if (this.initialized) return
      if (!this.token) {
        this.initialized = true
        return
      }

      try {
        const user = await authService.me()
        if (user) {
          this.user = user
          localStorage.setItem(USER_KEY, JSON.stringify(user))
        }
      } catch (error) {
        if (error.response?.status === 401) {
          this.clearSession()
        }
      } finally {
        this.initialized = true
      }
    },

    async login(credentials) {
      this.loading = true
      try {
        const payload = await authService.login(credentials)
        this.setSession(payload)
        this.initialized = true
        return payload
      } finally {
        this.loading = false
      }
    },

    async register(payload) {
      this.loading = true
      try {
        const session = await authService.register(payload)
        this.setSession(session)
        this.initialized = true
        return session
      } finally {
        this.loading = false
      }
    },

    async logout() {
      this.loading = true
      try {
        if (this.token) {
          await authService.logout()
        }
      } catch {
        // The local session is cleared even if the server cannot revoke it.
      } finally {
        this.clearSession()
        this.loading = false
      }
    },
  },
})
