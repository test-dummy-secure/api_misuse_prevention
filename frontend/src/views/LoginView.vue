<script setup>
import { reactive, ref } from 'vue'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Password from 'primevue/password'
import { useToast } from 'primevue/usetoast'
import { useAuthStore } from '../stores/auth'
import { getErrorMessage } from '../services/helpers'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const toast = useToast()

const form = reactive({
  email: '',
  password: '',
})
const formError = ref('')
const emailError = ref('')
const passwordError = ref('')
const submitting = ref(false)

function safeRedirect() {
  const target = typeof route.query.redirect === 'string' ? route.query.redirect : ''
  if (target.startsWith('/') && !target.startsWith('//')) {
    return target
  }
  return '/dashboard'
}

function extractFieldErrors(error) {
  const errors = error?.response?.data?.errors
  if (!errors || typeof errors !== 'object') return {}
  const out = {}
  for (const [key, messages] of Object.entries(errors)) {
    out[key] = Array.isArray(messages) ? messages.join(' ') : String(messages)
  }
  return out
}

async function submit() {
  formError.value = ''
  emailError.value = ''
  passwordError.value = ''

  if (!form.email.trim() || !form.password) {
    formError.value = 'Enter your email address and password.'
    return
  }

  submitting.value = true
  try {
    await auth.login({
      email: form.email.trim(),
      password: form.password,
    })
    toast.add({
      severity: 'success',
      summary: 'Signed in',
      detail: 'Your session is ready.',
      life: 2500,
    })
    await router.replace(safeRedirect())
  } catch (error) {
    const fieldErrors = extractFieldErrors(error)
    emailError.value = fieldErrors.email || ''
    passwordError.value = fieldErrors.password || ''

    if (!emailError.value && !passwordError.value) {
      formError.value = getErrorMessage(error, 'Sign in failed. Please try again.')
    }

    toast.add({
      severity: 'error',
      summary: 'Sign in failed',
      detail: emailError.value || passwordError.value || formError.value || 'Sign in failed.',
      life: 6000,
    })
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="flex min-h-screen bg-slate-100 dark:bg-slate-950">
    <div class="relative hidden w-1/2 overflow-hidden bg-slate-950 lg:flex">
      <div
        class="absolute inset-0 bg-gradient-to-br from-brand-950 via-slate-950 to-cyan-950/70"
      ></div>
      <div
        class="absolute -left-24 top-1/4 h-96 w-96 rounded-full bg-brand-600/20 blur-3xl"
      ></div>
      <div
        class="absolute -bottom-24 right-0 h-80 w-80 rounded-full bg-cyan-500/15 blur-3xl"
      ></div>

      <div class="relative z-10 flex w-full flex-col justify-between p-12 xl:p-16">
        <div class="flex items-center gap-3">
          <div
            class="flex h-10 w-10 items-center justify-center rounded-xl bg-white/10 text-white ring-1 ring-white/20 backdrop-blur"
          >
            <i class="pi pi-shield text-lg"></i>
          </div>
          <div>
            <p class="text-sm font-semibold text-white">API Security Assessment</p>
            <p class="text-xs text-slate-400">Gateway-aware API inventory</p>
          </div>
        </div>

        <div class="max-w-lg">
          <p class="mb-4 text-xs font-semibold uppercase tracking-[0.2em] text-brand-300">
            Evidence-based visibility
          </p>
          <h1 class="text-4xl font-semibold leading-tight tracking-tight text-white xl:text-5xl">
            Know every API your gateway exposes.
          </h1>
          <p class="mt-5 text-base leading-relaxed text-slate-300">
            Connect your API gateway, discover routes, and review security posture from a
            single assessment workspace.
          </p>

          <ul class="mt-8 space-y-4 text-sm text-slate-300">
            <li class="flex items-start gap-3">
              <i class="pi pi-check-circle mt-0.5 text-brand-400"></i>
              <span>Discover APIs from APISIX Admin API data only.</span>
            </li>
            <li class="flex items-start gap-3">
              <i class="pi pi-check-circle mt-0.5 text-brand-400"></i>
              <span>Track authentication and rate-limit indicators per route.</span>
            </li>
            <li class="flex items-start gap-3">
              <i class="pi pi-check-circle mt-0.5 text-brand-400"></i>
              <span>Keep gateway secrets out of the browser after save.</span>
            </li>
          </ul>
        </div>

        <p class="text-xs text-slate-500">
          API security assessment workspace
        </p>
      </div>
    </div>

    <div class="flex w-full items-center justify-center px-4 py-10 sm:px-8 lg:w-1/2">
      <div class="w-full max-w-md">
        <div class="mb-8 flex items-center gap-3 lg:hidden">
          <div
            class="flex h-10 w-10 items-center justify-center rounded-xl bg-brand-600 text-white shadow-sm shadow-brand-500/30"
          >
            <i class="pi pi-shield text-lg"></i>
          </div>
          <div>
            <p class="text-sm font-semibold text-slate-900 dark:text-white">API Security</p>
            <p class="text-xs text-slate-500 dark:text-slate-400">Assessment Platform</p>
          </div>
        </div>

        <div class="surface-card p-6 sm:p-8">
          <h2 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-white">
            Sign in
          </h2>
          <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
            Use your assessment platform account.
          </p>

          <Message
            v-if="formError"
            severity="error"
            :closable="false"
            class="mt-5"
          >
            {{ formError }}
          </Message>

          <form class="mt-6 space-y-5" @submit.prevent="submit">
            <div>
              <label for="email" class="field-label">Email</label>
              <InputText
                id="email"
                v-model="form.email"
                type="email"
                autocomplete="email"
                placeholder="you@example.com"
                class="w-full"
                :invalid="!!emailError"
                :disabled="submitting"
              />
              <p v-if="emailError" class="mt-2 text-sm text-red-600 dark:text-red-400">
                {{ emailError }}
              </p>
            </div>

            <div>
              <label for="password" class="field-label">Password</label>
              <Password
                v-model="form.password"
                input-id="password"
                :feedback="false"
                toggle-mask
                autocomplete="current-password"
                placeholder="Enter your password"
                class="w-full"
                input-class="w-full"
                :invalid="!!passwordError"
                :disabled="submitting"
              />
              <p v-if="passwordError" class="mt-2 text-sm text-red-600 dark:text-red-400">
                {{ passwordError }}
              </p>
            </div>

            <Button
              type="submit"
              label="Sign in"
              icon="pi pi-sign-in"
              class="w-full"
              :loading="submitting"
              :disabled="submitting"
            />
          </form>

          <p class="mt-6 text-center text-sm text-slate-500 dark:text-slate-400">
            Need an account?
            <RouterLink
              :to="{ name: 'register' }"
              class="font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300"
            >
              Create an account
            </RouterLink>
          </p>
        </div>

        <p class="mt-6 text-center text-xs text-slate-500 dark:text-slate-400">
          API access is authenticated. Sessions expire based on backend policy.
        </p>
      </div>
    </div>
  </div>
</template>
