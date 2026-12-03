<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import Button from 'primevue/button'
import Card from 'primevue/card'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Message from 'primevue/message'
import ProgressSpinner from 'primevue/progressspinner'
import Tag from 'primevue/tag'
import { useToast } from 'primevue/usetoast'
import { getDashboardSummary } from '../services/dashboard'
import { formatDateTime, getErrorMessage, titleCase } from '../services/helpers'

const toast = useToast()
const summary = ref(null)
const loading = ref(true)
const error = ref('')

const metricCards = [
  { key: 'gateways', label: 'Gateway Connections', icon: 'pi pi-link', route: 'gateway-connections' },
  { key: 'projects', label: 'Projects', icon: 'pi pi-folder', route: 'projects' },
  { key: 'discovered_apis', label: 'Discovered APIs', icon: 'pi pi-search', route: 'discovered-apis' },
  { key: 'assessed_apis', label: 'Assessed APIs', icon: 'pi pi-check-circle', route: 'dashboard' },
  { key: 'pending_assessments', label: 'Pending Assessments', icon: 'pi pi-clock', route: 'dashboard' },
  { key: 'findings', label: 'Findings', icon: 'pi pi-flag', route: 'dashboard' },
  {
    key: 'critical_high_findings',
    label: 'Critical / High Findings',
    icon: 'pi pi-exclamation-triangle',
    route: 'dashboard',
  },
]

const activities = computed(() => {
  const value = summary.value?.latest_activity
  return Array.isArray(value) ? value : []
})

const hasNoWorkspaceData = computed(() => {
  if (!summary.value) return false
  return (
    metricValue('projects') === 0 &&
    metricValue('gateways') === 0 &&
    metricValue('discovered_apis') === 0
  )
})

function metricValue(key) {
  const value = Number(summary.value?.[key] ?? 0)
  return Number.isFinite(value) ? value : 0
}

function activityPrimary(row) {
  if (typeof row === 'string') return row
  return (
    row?.description ||
    row?.message ||
    row?.action ||
    row?.event ||
    row?.event_type ||
    row?.type ||
    'Activity recorded'
  )
}

function activitySubject(row) {
  if (!row || typeof row !== 'object') return ''
  const subject = row.subject_type || row.subject || row.resource_type
  const id = row.subject_id || row.resource_id
  if (subject && id) return `${titleCase(subject)} #${id}`
  if (subject) return titleCase(subject)
  return ''
}

function activityActor(row) {
  if (!row || typeof row !== 'object') return '—'
  return (
    row.user?.name ||
    row.user?.email ||
    row.user_name ||
    row.actor_name ||
    (typeof row.actor === 'string' ? row.actor : '') ||
    '—'
  )
}

function activityWhen(row) {
  if (!row || typeof row !== 'object') return '—'
  return formatDateTime(row.created_at || row.occurred_at || row.timestamp || row.at)
}

async function loadSummary() {
  loading.value = true
  error.value = ''
  try {
    summary.value = await getDashboardSummary()
  } catch (requestError) {
    error.value = getErrorMessage(requestError, 'Unable to load the dashboard summary.')
    toast.add({
      severity: 'error',
      summary: 'Dashboard unavailable',
      detail: error.value,
      life: 6000,
    })
  } finally {
    loading.value = false
  }
}

onMounted(loadSummary)
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
      <div>
        <h2 class="page-heading">Dashboard</h2>
        <p class="page-subheading">
          Live assessment coverage from your projects, gateways and API inventory.
        </p>
      </div>
      <Button
        label="Refresh"
        icon="pi pi-refresh"
        severity="secondary"
        outlined
        :loading="loading"
        @click="loadSummary"
      />
    </div>

    <Message v-if="error" severity="error" :closable="false">
      <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <span>{{ error }}</span>
        <Button
          label="Try again"
          icon="pi pi-refresh"
          size="small"
          severity="danger"
          text
          @click="loadSummary"
        />
      </div>
    </Message>

    <div v-if="loading && !summary" class="surface-card flex items-center justify-center py-24">
      <div class="flex flex-col items-center gap-3 text-sm text-slate-500 dark:text-slate-400">
        <ProgressSpinner style="width: 40px; height: 40px" stroke-width="4" />
        <span>Loading dashboard summary…</span>
      </div>
    </div>

    <template v-else>
      <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Card
          v-for="card in metricCards"
          :key="card.key"
          class="surface-card"
          :pt="{ body: { class: 'p-5' }, content: { class: 'p-0' } }"
        >
          <template #content>
            <div class="flex items-start justify-between gap-3">
              <div
                class="flex h-10 w-10 items-center justify-center rounded-lg bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300"
              >
                <i :class="[card.icon, 'text-base']"></i>
              </div>
              <Tag
                v-if="card.key === 'critical_high_findings' && metricValue(card.key) > 0"
                value="Review"
                severity="danger"
              />
            </div>
            <p class="mt-4 text-3xl font-semibold tracking-tight text-slate-900 dark:text-white">
              {{ metricValue(card.key) }}
            </p>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
              {{ card.label }}
            </p>
          </template>
        </Card>
      </div>

      <div
        v-if="hasNoWorkspaceData"
        class="surface-card border-dashed p-6 sm:p-8"
      >
        <div class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
          <div class="flex items-start gap-4">
            <div
              class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-brand-50 text-brand-600 dark:bg-brand-500/10 dark:text-brand-300"
            >
              <i class="pi pi-compass text-xl"></i>
            </div>
            <div>
              <h3 class="text-base font-semibold text-slate-900 dark:text-white">
                No assessment data yet
              </h3>
              <p class="mt-1 max-w-2xl text-sm text-slate-500 dark:text-slate-400">
                Create a project, add an environment and connect your APISIX gateway. Dashboard
                metrics will populate from the API after discovery.
              </p>
            </div>
          </div>
          <div class="flex flex-wrap gap-2">
            <RouterLink :to="{ name: 'projects' }">
              <Button label="Create a project" icon="pi pi-plus" size="small" />
            </RouterLink>
            <RouterLink :to="{ name: 'gateway-connections' }">
              <Button
                label="Connect gateway"
                icon="pi pi-link"
                size="small"
                severity="secondary"
                outlined
              />
            </RouterLink>
          </div>
        </div>
      </div>

      <section class="surface-card overflow-hidden">
        <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-5 py-4 dark:border-slate-800">
          <div>
            <h3 class="text-base font-semibold text-slate-900 dark:text-white">Latest activity</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400">
              Recent records returned by the dashboard summary endpoint.
            </p>
          </div>
          <Tag
            v-if="activities.length"
            :value="`${activities.length} recent`"
            severity="secondary"
          />
        </div>

        <DataTable :value="activities" data-key="id" size="small" striped-rows>
          <Column header="Activity">
            <template #body="{ data }">
              <div class="min-w-0">
                <p class="font-medium text-slate-800 dark:text-slate-100">
                  {{ activityPrimary(data) }}
                </p>
                <p v-if="activitySubject(data)" class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">
                  {{ activitySubject(data) }}
                </p>
              </div>
            </template>
          </Column>
          <Column header="Actor" style="width: 14rem">
            <template #body="{ data }">
              <span class="text-sm text-slate-600 dark:text-slate-300">
                {{ activityActor(data) }}
              </span>
            </template>
          </Column>
          <Column header="When" style="width: 12rem">
            <template #body="{ data }">
              <span class="text-sm text-slate-600 dark:text-slate-300">
                {{ activityWhen(data) }}
              </span>
            </template>
          </Column>

          <template #empty>
            <div class="empty-state">
              <div class="empty-state-icon">
                <i class="pi pi-history"></i>
              </div>
              <p class="text-sm font-medium text-slate-700 dark:text-slate-200">
                No activity recorded yet
              </p>
              <p class="mt-1 max-w-md text-sm text-slate-500 dark:text-slate-400">
                Discovery syncs and assessment actions will appear here when the backend reports
                them.
              </p>
            </div>
          </template>
        </DataTable>
      </section>
    </template>
  </div>
</template>
