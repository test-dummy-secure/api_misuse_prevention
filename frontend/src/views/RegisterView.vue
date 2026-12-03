<script setup>
import { reactive, ref } from 'vue'
import { useRouter, RouterLink } from 'vue-router'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Password from 'primevue/password'
import { useToast } from 'primevue/usetoast'
import { useAuthStore } from '../stores/auth'
import { getErrorMessage } from '../services/helpers'

const auth = useAuthStore()
const router = useRouter()
const toast = useToast()

const form = reactive({
  name: '',
  email: '',
  password: '',
  password_confirmation: '',
})
const formError = ref('')
const submitting = ref(false)

async function submit() {
  formError.value = ''

  if (!form.name.trim() || !form.email.trim() || !form.password) {
    formError.value = 'Enter your name, email address and password.'
    return
  }

  if (form.password.length < 8) {
    formError.value = 'Password must be at least 8 characters.'
    return
  }

  if (form.password !== form.password_confirmation) {
    formError.value = 'Password confirmation does not match.'
    return
  }

  submitting.value = true
  try {
    const session = await auth.register({
      name: form.name.trim(),
      email: form.email.trim(),
      password: form.password,
      password_confirmation: form.password_confirmation,
    })

    toast.add({
      severity: 'success',
      summary: 'Account created',
      detail: session?.token ? 'You are now signed in.' : 'Sign in with your new account.',
      life: 3500,
    })

    if (session?.token || auth.isAuthenticated) {
      await router.replace({ name: 'dashboard' })
    } else {
      await router.replace({ name: 'login' })
    }
  } catch (error) {
    formError.value = getErrorMessage(
      error,
      'Registration failed. Review the form and try again.',
    )
    toast.add({
      severity: 'error',
      summary: 'Registration failed',
      detail: formError.value,
      life: 7000,
    })
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="flex min-h-screen items-center justify-center bg-slate-100 px-4 py-10 dark:bg-slate-950 sm:px-8">
    <div class="w-full max-w-md">
      <div class="mb-8 flex items-center justify-center gap-3">
        <div
          class="flex h-11 w-11 items-center justify-center rounded-xl bg-brand-600 text-white shadow-sm shadow-brand-500/30"
        >
          <i class="pi pi-shield text-lg"></i>
        </div>
        <div>
          <p class="text-sm font-semibold text-slate-900 dark:text-white">API Security</p>
          <p class="text-xs text-slate-500 dark:text-slate-400">Assessment Platform</p>
        </div>
      </div>

      <div class="surface-card p-6 sm:p-8">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-white">
          Create your account
        </h1>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
          Set up access to your assessment workspace.
        </p>

        <Message v-if="formError" severity="error" :closable="false" class="mt-5">
          {{ formError }}
        </Message>

        <form class="mt-6 space-y-5" @submit.prevent="submit">
          <div>
            <label for="name" class="field-label">Name</label>
            <InputText
              id="name"
              v-model="form.name"
              autocomplete="name"
              placeholder="Your name"
              class="w-full"
              :disabled="submitting"
            />
          </div>

          <div>
            <label for="email" class="field-label">Email</label>
            <InputText
              id="email"
              v-model="form.email"
              type="email"
              autocomplete="email"
              placeholder="you@example.com"
              class="w-full"
              :disabled="submitting"
            />
          </div>

          <div>
            <label for="password" class="field-label">Password</label>
            <Password
              v-model="form.password"
              input-id="password"
              toggle-mask
              autocomplete="new-password"
              placeholder="At least 8 characters"
              class="w-full"
              input-class="w-full"
              :disabled="submitting"
            />
          </div>

          <div>
            <label for="password_confirmation" class="field-label">Confirm password</label>
            <Password
              v-model="form.password_confirmation"
              input-id="password_confirmation"
              :feedback="false"
              toggle-mask
              autocomplete="new-password"
              placeholder="Repeat your password"
              class="w-full"
              input-class="w-full"
              :disabled="submitting"
            />
          </div>

          <Button
            type="submit"
            label="Create account"
            icon="pi pi-user-plus"
            class="w-full"
            :loading="submitting"
            :disabled="submitting"
          />
        </form>

        <p class="mt-6 text-center text-sm text-slate-500 dark:text-slate-400">
          Already have an account?
          <RouterLink
            :to="{ name: 'login' }"
            class="font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300"
          >
            Sign in
          </RouterLink>
        </p>
      </div>
    </div>
  </div>
</template>
