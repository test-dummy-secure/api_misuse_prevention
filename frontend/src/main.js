import { createApp } from 'vue'
import PrimeVue from 'primevue/config'
import Aura from '@primevue/themes/aura'
import ToastService from 'primevue/toastservice'
import ConfirmationService from 'primevue/confirmationservice'
import 'primeicons/primeicons.css'

import App from './App.vue'
import router from './router'
import pinia from './stores'
import { useAuthStore } from './stores/auth'
import { setUnauthorizedHandler } from './services/api'
import './style.css'

const storedTheme = localStorage.getItem('theme')
const prefersDark =
  typeof window.matchMedia === 'function' &&
  window.matchMedia('(prefers-color-scheme: dark)').matches
const useDark = storedTheme ? storedTheme === 'dark' : prefersDark
document.documentElement.classList.toggle('dark', useDark)

const app = createApp(App)

app.use(pinia)
app.use(router)
app.use(PrimeVue, {
  ripple: true,
  theme: {
    preset: Aura,
    options: {
      darkModeSelector: '.dark',
      cssLayer: false,
    },
  },
})
app.use(ToastService)
app.use(ConfirmationService)

const auth = useAuthStore(pinia)

setUnauthorizedHandler(() => {
  auth.clearSession()
  const current = router.currentRoute.value

  // The initial navigation is already handled by the auth guard. Only redirect
  // here when an authenticated page receives a 401 from an API call.
  if (current.name && current.name !== 'login' && current.name !== 'register') {
    router.replace({
      name: 'login',
      query: current.fullPath && current.fullPath !== '/' ? { redirect: current.fullPath } : {},
    })
  }
})

app.mount('#app')
