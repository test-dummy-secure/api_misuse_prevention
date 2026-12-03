<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Drawer from 'primevue/drawer'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import ProgressSpinner from 'primevue/progressspinner'
import Select from 'primevue/select'
import Tag from 'primevue/tag'
import { useToast } from 'primevue/usetoast'
import { listDiscoveredApis } from '../services/discoveredApis'
import { listGatewayConnections } from '../services/gateways'
import { listEnvironments, listProjects } from '../services/projects'
import {
  formatDateTime,
  getErrorMessage,
  prettyJson,
  redactSensitive,
  statusSeverity,
  titleCase,
} from '../services/helpers'

const toast = useToast()

const items = ref([])
const meta = ref(null)
const loading = ref(true)
const error = ref('')
const page = ref(1)

const projects = ref([])
const connections = ref([])
const environments = ref([])

const filters = reactive({
  project_id: null,
  environment_id: null,
  gateway_connection_id: null,
  status: null,
  search: '',
})

const statusOptions = [
  { label: 'Active', value: 'active' },
  { label: 'Discovered', value: 'discovered' },
  { label: 'Changed', value: 'changed' },
  { label: 'Removed from gateway', value: 'removed_from_gateway' },
]

const detailVisible = ref(false)
const selected = ref(null)

const connectionOptions = computed(() => {
  const source = filters.project_id
    ? connections.value.filter(
        (connection) =>
          String(connection.project_id ?? connection.project?.id) ===
          String(filters.project_id),
      )
    : connections.value

  return source.map((connection) => ({
    ...connection,
    label:
      connection.name +
      (connection.environment?.name ? ` · ${connection.environment.name}` : ''),
  }))
})

const currentPage = computed(() => Number(meta.value?.current_page) || page.value)
const lastPage = computed(() => Number(meta.value?.last_page) || 1)
const totalRecords = computed(() => Number(meta.value?.total) || items.value.length)
const firstRecord = computed(() => {
  if (!items.value.length) return 0
  return Number(meta.value?.from) || (currentPage.value - 1) * (Number(meta.value?.per_page) || items.value.length) + 1
})
const lastRecord = computed(() => {
  if (!items.value.length) return 0
  return Number(meta.value?.to) || firstRecord.value + items.value.length - 1
})
const filtersActive = computed(
  () =>
    Boolean(filters.project_id) ||
    Boolean(filters.environment_id) ||
    Boolean(filters.gateway_connection_id) ||
    Boolean(filters.status) ||
    Boolean(filters.search.trim()),
)

function rawConfigOf(row) {
  return (
    row?.raw_gateway_config ||
    row?.gateway_resource?.payload_json ||
    row?.raw_payload ||
    row?.payload_json ||
    null
  )
}

function externalIdOf(row) {
  return (
    row.external_route_id ??
    row.external_id ??
    row.gateway_resource?.external_id ??
    '—'
  )
}

function pathOf(row) {
  if (row.path) return row.path
  if (Array.isArray(row.uris) && row.uris.length) return row.uris.join(', ')
  if (row.uri) return row.uri
  const raw = rawConfigOf(row)
  if (raw && typeof raw === 'object') {
    if (raw.uri) return raw.uri
    if (Array.isArray(raw.uris)) return raw.uris.join(', ')
  }
  return '—'
}

function methodsOf(row) {
  let value = row.methods_json ?? row.methods
  if (value === undefined || value === null || value === '') {
    value = rawConfigOf(row)?.methods
  }
  if (Array.isArray(value)) {
    return value.map((method) => String(method))
  }
  if (typeof value === 'string') {
    try {
      const parsed = JSON.parse(value)
      if (Array.isArray(parsed)) return parsed.map((method) => String(method))
    } catch {
      // Fall through to comma-separated parsing.
    }
    return value
      .split(',')
      .map((method) => method.trim())
      .filter(Boolean)
  }
  return []
}

function gatewayNameOf(row) {
  if (row.gateway_connection?.name || row.gateway_connection_name) {
    return row.gateway_connection?.name || row.gateway_connection_name
  }
  const connection = connections.value.find(
    (item) => String(item.id) === String(row.gateway_connection_id),
  )
  if (connection) return connection.name
  if (row.gateway_connection_id) return `Gateway #${row.gateway_connection_id}`
  return '—'
}

function serviceOf(row) {
  return row.service_name || row.service?.name || row.service_id || '—'
}

function projectOf(row) {
  if (row.project?.name || row.project_name) {
    return row.project?.name || row.project_name
  }
  const project = projects.value.find(
    (item) => String(item.id) === String(row.project_id),
  )
  if (project) return project.name
  if (row.project_id) return `Project #${row.project_id}`
  return '—'
}

function environmentOf(row) {
  if (row.environment?.name || row.environment_name) {
    return row.environment?.name || row.environment_name
  }
  const environment = environments.value.find(
    (item) => String(item.id) === String(row.environment_id),
  )
  if (environment) return environment.name
  if (row.environment_id) return `Environment #${row.environment_id}`
  return '—'
}

function pluginsValue(row) {
  let value = row.plugins_json ?? row.plugins ?? rawConfigOf(row)?.plugins
  if (typeof value === 'string' && value.trim()) {
    try {
      value = JSON.parse(value)
    } catch {
      return value
    }
  }
  return value
}

function pluginKeys(row) {
  const value = pluginsValue(row)
  if (!value) return []
  if (Array.isArray(value)) {
    return value
      .map((plugin) => {
        if (typeof plugin === 'string') return plugin
        return plugin?.name || plugin?.key || ''
      })
      .filter(Boolean)
  }
  if (typeof value === 'object') return Object.keys(value)
  if (typeof value === 'string') {
    return value
      .split(',')
      .map((plugin) => plugin.trim())
      .filter(Boolean)
  }
  return []
}

function hasPluginData(row) {
  const value = pluginsValue(row)
  if (value === undefined || value === null) return false
  if (typeof value === 'string') return value.trim() !== ''
  return true
}

function indicator(row, kind) {
  if (kind === 'auth') {
    if (typeof row.has_auth === 'boolean') {
      return row.has_auth ? 'yes' : 'no'
    }
    if (typeof row.auth_required === 'boolean') {
      return row.auth_required ? 'yes' : 'no'
    }
    if (Array.isArray(row.auth_plugins)) {
      return row.auth_plugins.length ? 'yes' : 'no'
    }
  }

  if (kind === 'rate-limit') {
    if (typeof row.rate_limit_enabled === 'boolean') {
      return row.rate_limit_enabled ? 'yes' : 'no'
    }
    if (typeof row.has_rate_limit === 'boolean') {
      return row.has_rate_limit ? 'yes' : 'no'
    }
    if (Array.isArray(row.rate_limit_plugins)) {
      return row.rate_limit_plugins.length ? 'yes' : 'no'
    }
  }

  if (!hasPluginData(row)) return 'unknown'

  const keys = pluginKeys(row)
  if (kind === 'auth') {
    return keys.some((key) => /auth|jwt|key-auth|hmac|basic|oauth|openid|ldap/i.test(key))
      ? 'yes'
      : 'no'
  }
  return keys.some((key) => /rate|limit|throttle/i.test(key)) ? 'yes' : 'no'
}

function authTag(row) {
  const state = indicator(row, 'auth')
  if (state === 'yes') return { label: 'Auth', severity: 'success', icon: 'pi pi-lock' }
  if (state === 'no') return { label: 'No auth', severity: 'warn', icon: 'pi pi-unlock' }
  return { label: 'Auth ?', severity: 'secondary', icon: 'pi pi-question-circle' }
}

function rateLimitTag(row) {
  const state = indicator(row, 'rate-limit')
  if (state === 'yes') return { label: 'Rate limit', severity: 'success', icon: 'pi pi-gauge' }
  if (state === 'no') return { label: 'No limit', severity: 'warn', icon: 'pi pi-exclamation-circle' }
  return { label: 'Limit ?', severity: 'secondary', icon: 'pi pi-question-circle' }
}

function statusOf(row) {
  return row.status || row.discovery_status || 'unknown'
}

function firstDiscoveredOf(row) {
  return row.first_discovered_at || row.first_seen_at || row.created_at
}

function lastDiscoveredOf(row) {
  return row.last_discovered_at || row.last_seen_at || row.last_updated_at
}

function buildParams() {
  const params = { page: page.value }
  if (filters.project_id) params.project_id = filters.project_id
  if (filters.environment_id) params.environment_id = filters.environment_id
  if (filters.gateway_connection_id) params.gateway_connection_id = filters.gateway_connection_id
  if (filters.status) params.status = filters.status
  if (filters.search.trim()) params.search = filters.search.trim()
  return params
}

async function loadApis() {
  loading.value = true
  error.value = ''
  try {
    const result = await listDiscoveredApis(buildParams())
    items.value = result.items
    meta.value = result.meta
  } catch (requestError) {
    error.value = getErrorMessage(requestError, 'Unable to load discovered APIs.')
    toast.add({
      severity: 'error',
      summary: 'Inventory unavailable',
      detail: error.value,
      life: 6000,
    })
  } finally {
    loading.value = false
  }
}

async function loadReferenceData() {
  const [projectsResult, connectionsResult] = await Promise.allSettled([
    listProjects(),
    listGatewayConnections(),
  ])

  if (projectsResult.status === 'fulfilled') {
    projects.value = projectsResult.value
  } else {
    toast.add({
      severity: 'error',
      summary: 'Projects unavailable',
      detail: getErrorMessage(projectsResult.reason, 'Unable to load project filters.'),
      life: 6000,
    })
  }

  if (connectionsResult.status === 'fulfilled') {
    connections.value = connectionsResult.value
  } else {
    toast.add({
      severity: 'error',
      summary: 'Gateways unavailable',
      detail: getErrorMessage(connectionsResult.reason, 'Unable to load gateway filters.'),
      life: 6000,
    })
  }
}

async function onProjectChange() {
  filters.environment_id = null
  filters.gateway_connection_id = null
  environments.value = []
  page.value = 1

  if (filters.project_id) {
    try {
      environments.value = await listEnvironments(filters.project_id)
    } catch (requestError) {
      toast.add({
        severity: 'error',
        summary: 'Environments unavailable',
        detail: getErrorMessage(requestError, 'Unable to load environments for this project.'),
        life: 6000,
      })
    }
  }

  await loadApis()
}

function applyFilters() {
  page.value = 1
  loadApis()
}

function resetFilters() {
  filters.project_id = null
  filters.environment_id = null
  filters.gateway_connection_id = null
  filters.status = null
  filters.search = ''
  environments.value = []
  page.value = 1
  loadApis()
}

function goToPage(target) {
  const next = Math.min(Math.max(1, target), lastPage.value)
  if (next === currentPage.value) return
  page.value = next
  loadApis()
  window.scrollTo({ top: 0, behavior: 'smooth' })
}

function openDetail(row) {
  selected.value = row
  detailVisible.value = true
}

const rawGatewayConfig = computed(() => rawConfigOf(selected.value))
const pluginsConfig = computed(
  () => selected.value?.plugins_json ?? selected.value?.plugins ?? rawConfigOf(selected.value)?.plugins,
)
const upstreamConfig = computed(
  () =>
    selected.value?.upstream_json ??
    selected.value?.upstream ??
    rawConfigOf(selected.value)?.upstream,
)

const categories = computed(() => {
  const row = selected.value
  if (!row) return []
  const source = row.categories ?? row.api_categories ?? row.category_mappings ?? []
  if (!Array.isArray(source)) return []

  return source
    .map((entry) => {
      if (typeof entry === 'string') {
        return { name: entry, confidence: null, reasoning: '', source: '' }
      }
      const category = entry.api_category ?? entry.category ?? entry
      return {
        name: category?.name || category?.slug || entry.name || 'Unnamed category',
        confidence: entry.confidence ?? category?.confidence ?? null,
        reasoning: entry.reasoning ?? category?.reasoning ?? '',
        source: entry.source ?? category?.source ?? '',
      }
    })
    .filter((category) => category.name)
})

const testProfile = computed(
  () =>
    selected.value?.test_profile ??
    selected.value?.test_profile_json ??
    selected.value?.test_profiles ??
    selected.value?.applicable_tests ??
    null,
)

const applicableTests = computed(() => {
  const source = testProfile.value
  if (!source) return []
  if (Array.isArray(source)) return source
  if (Array.isArray(source.tests)) return source.tests
  if (Array.isArray(source.profile)) return source.profile
  if (Array.isArray(source.profile_json)) return source.profile_json
  if (Array.isArray(source.applicable_tests)) return source.applicable_tests
  return []
})

function testLabel(test) {
  if (typeof test === 'string') return test
  return test?.name || test?.key || test?.test_key || test?.id || 'Test'
}

function testCategory(test) {
  if (!test || typeof test !== 'object') return ''
  return test.category || test.category_name || ''
}

function categoryConfidence(category) {
  if (category.confidence === null || category.confidence === undefined) return ''
  return String(category.confidence)
}

onMounted(async () => {
  await Promise.allSettled([loadReferenceData(), loadApis()])
})
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
      <div>
        <h2 class="page-heading">Discovered APIs</h2>
        <p class="page-subheading">
          API inventory normalized from gateway discovery. Filters and rows come from the backend.
        </p>
      </div>
      <Button
        label="Refresh"
        icon="pi pi-refresh"
        severity="secondary"
        outlined
        :loading="loading"
        @click="loadApis"
      />
    </div>

    <section class="surface-card p-4 sm:p-5">
      <div class="filter-grid">
        <div>
          <label for="filter-project" class="field-label">Project</label>
          <Select
            v-model="filters.project_id"
            input-id="filter-project"
            :options="projects"
            option-label="name"
            option-value="id"
            placeholder="All projects"
            filter
            show-clear
            class="w-full"
            @change="onProjectChange"
          />
        </div>
        <div>
          <label for="filter-environment" class="field-label">Environment</label>
          <Select
            v-model="filters.environment_id"
            input-id="filter-environment"
            :options="environments"
            option-label="name"
            option-value="id"
            :placeholder="filters.project_id ? 'All environments' : 'Select a project first'"
            show-clear
            class="w-full"
            :disabled="!filters.project_id"
            @change="applyFilters"
          />
        </div>
        <div>
          <label for="filter-connection" class="field-label">Gateway connection</label>
          <Select
            v-model="filters.gateway_connection_id"
            input-id="filter-connection"
            :options="connectionOptions"
            option-label="label"
            option-value="id"
            placeholder="All gateways"
            filter
            show-clear
            class="w-full"
            @change="applyFilters"
          />
        </div>
        <div>
          <label for="filter-status" class="field-label">Discovery status</label>
          <Select
            v-model="filters.status"
            input-id="filter-status"
            :options="statusOptions"
            option-label="label"
            option-value="value"
            placeholder="Any status"
            show-clear
            editable
            class="w-full"
            @change="applyFilters"
          />
        </div>
        <div>
          <label for="filter-search" class="field-label">Search</label>
          <InputText
            id="filter-search"
            v-model="filters.search"
            placeholder="Path, external ID or service"
            class="w-full"
            @keyup.enter="applyFilters"
          />
        </div>
      </div>

      <div class="mt-4 flex flex-wrap items-center justify-end gap-2">
        <Button
          label="Reset"
          icon="pi pi-filter-slash"
          severity="secondary"
          text
          @click="resetFilters"
        />
        <Button label="Apply filters" icon="pi pi-filter" @click="applyFilters" />
      </div>
    </section>

    <Message v-if="error" severity="error" :closable="false">
      <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <span>{{ error }}</span>
        <Button
          label="Try again"
          icon="pi pi-refresh"
          size="small"
          severity="danger"
          text
          @click="loadApis"
        />
      </div>
    </Message>

    <section class="surface-card overflow-hidden">
      <div class="flex flex-col gap-2 border-b border-slate-200 px-5 py-4 dark:border-slate-800 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h3 class="text-base font-semibold text-slate-900 dark:text-white">API inventory</h3>
          <p class="text-xs text-slate-500 dark:text-slate-400">
            Showing {{ firstRecord }}–{{ lastRecord }} of {{ totalRecords }} records
          </p>
        </div>
        <Tag v-if="filtersActive" value="Filtered" severity="info" />
      </div>

      <DataTable
        :value="items"
        data-key="id"
        size="small"
        striped-rows
        scrollable
        :loading="loading"
      >
        <Column header="External ID / Name" style="min-width: 12rem">
          <template #body="{ data }">
            <div class="min-w-0">
              <p class="font-mono text-xs font-medium text-slate-800 dark:text-slate-100">
                {{ externalIdOf(data) }}
              </p>
              <p
                v-if="data.name"
                class="mt-1 max-w-[16rem] truncate text-xs text-slate-500 dark:text-slate-400"
                :title="data.name"
              >
                {{ data.name }}
              </p>
            </div>
          </template>
        </Column>
        <Column header="Path" style="min-width: 13rem">
          <template #body="{ data }">
            <span class="block max-w-[18rem] truncate font-mono text-xs text-slate-700 dark:text-slate-200" :title="pathOf(data)">
              {{ pathOf(data) }}
            </span>
          </template>
        </Column>
        <Column header="Methods" style="min-width: 9rem">
          <template #body="{ data }">
            <div v-if="methodsOf(data).length" class="flex flex-wrap gap-1">
              <Tag
                v-for="method in methodsOf(data)"
                :key="`${data.id}-${method}`"
                :value="method.toUpperCase()"
                severity="secondary"
              />
            </div>
            <span v-else class="text-xs text-slate-400 dark:text-slate-500">—</span>
          </template>
        </Column>
        <Column header="Gateway / Service" style="min-width: 13rem">
          <template #body="{ data }">
            <p class="text-sm text-slate-700 dark:text-slate-200">{{ gatewayNameOf(data) }}</p>
            <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">{{ serviceOf(data) }}</p>
          </template>
        </Column>
        <Column header="Controls" style="min-width: 10rem">
          <template #body="{ data }">
            <div class="flex flex-wrap gap-1">
              <Tag
                :value="authTag(data).label"
                :severity="authTag(data).severity"
                :icon="authTag(data).icon"
              />
              <Tag
                :value="rateLimitTag(data).label"
                :severity="rateLimitTag(data).severity"
                :icon="rateLimitTag(data).icon"
              />
            </div>
          </template>
        </Column>
        <Column header="Discovery" style="width: 9rem">
          <template #body="{ data }">
            <Tag :value="titleCase(statusOf(data))" :severity="statusSeverity(statusOf(data))" />
          </template>
        </Column>
        <Column header="First / Last discovered" style="min-width: 12rem">
          <template #body="{ data }">
            <p class="text-xs text-slate-600 dark:text-slate-300">
              First: {{ formatDateTime(firstDiscoveredOf(data)) }}
            </p>
            <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">
              Last: {{ formatDateTime(lastDiscoveredOf(data)) }}
            </p>
          </template>
        </Column>
        <Column header="Actions" style="width: 6rem">
          <template #body="{ data }">
            <Button
              label="View"
              icon="pi pi-external-link"
              size="small"
              severity="secondary"
              text
              @click="openDetail(data)"
            />
          </template>
        </Column>

        <template #empty>
          <div class="empty-state">
            <div class="empty-state-icon">
              <i class="pi pi-search"></i>
            </div>
            <p class="text-sm font-medium text-slate-700 dark:text-slate-200">
              {{ filtersActive ? 'No APIs match these filters' : 'No discovered APIs yet' }}
            </p>
            <p class="mt-1 max-w-md text-sm text-slate-500 dark:text-slate-400">
              {{
                filtersActive
                  ? 'Adjust or reset the filters to see other inventory records.'
                  : 'Add a gateway connection and run a discovery sync. Records will appear only after the backend returns them.'
              }}
            </p>
            <Button
              v-if="filtersActive"
              label="Reset filters"
              icon="pi pi-filter-slash"
              severity="secondary"
              outlined
              class="mt-5"
              @click="resetFilters"
            />
          </div>
        </template>
      </DataTable>

      <div class="flex flex-col gap-3 border-t border-slate-200 px-5 py-3 dark:border-slate-800 sm:flex-row sm:items-center sm:justify-between">
        <p class="text-xs text-slate-500 dark:text-slate-400">
          Page {{ currentPage }} of {{ lastPage }} · {{ totalRecords }} total
        </p>
        <div class="flex items-center gap-2">
          <Button
            label="Previous"
            icon="pi pi-chevron-left"
            size="small"
            severity="secondary"
            outlined
            :disabled="loading || currentPage <= 1"
            @click="goToPage(currentPage - 1)"
          />
          <Button
            label="Next"
            icon="pi pi-chevron-right"
            icon-pos="right"
            size="small"
            severity="secondary"
            outlined
            :disabled="loading || currentPage >= lastPage"
            @click="goToPage(currentPage + 1)"
          />
        </div>
      </div>
    </section>

    <Drawer
      v-model:visible="detailVisible"
      position="right"
      :style="{ width: '48rem', maxWidth: '96vw' }"
      :breakpoints="{ '768px': '96vw' }"
    >
      <template #header>
        <div class="min-w-0 pr-4">
          <p class="text-base font-semibold text-slate-900 dark:text-white">API detail</p>
          <p class="mt-0.5 truncate font-mono text-xs text-slate-500 dark:text-slate-400">
            {{ selected ? externalIdOf(selected) : '' }}
          </p>
        </div>
      </template>

      <div v-if="selected" class="space-y-6">
        <div class="flex flex-wrap items-center gap-2">
          <Tag
            :value="titleCase(statusOf(selected))"
            :severity="statusSeverity(statusOf(selected))"
          />
          <Tag
            :value="authTag(selected).label"
            :severity="authTag(selected).severity"
            :icon="authTag(selected).icon"
          />
          <Tag
            :value="rateLimitTag(selected).label"
            :severity="rateLimitTag(selected).severity"
            :icon="rateLimitTag(selected).icon"
          />
          <Tag
            v-if="selected.exposure"
            :value="`Exposure: ${titleCase(selected.exposure)}`"
            severity="secondary"
          />
        </div>

        <div>
          <h3 class="text-sm font-semibold text-slate-900 dark:text-white">
            {{ selected.name || 'Unnamed API' }}
          </h3>
          <p class="mt-1 break-all font-mono text-sm text-brand-700 dark:text-brand-300">
            {{ pathOf(selected) }}
          </p>
        </div>

        <dl class="grid gap-3 sm:grid-cols-2">
          <div class="surface-muted p-3">
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
              External route ID
            </dt>
            <dd class="mt-1 break-all font-mono text-sm text-slate-800 dark:text-slate-100">
              {{ externalIdOf(selected) }}
            </dd>
          </div>
          <div class="surface-muted p-3">
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
              Methods
            </dt>
            <dd class="mt-1 text-sm text-slate-800 dark:text-slate-100">
              {{ methodsOf(selected).length ? methodsOf(selected).join(', ') : '—' }}
            </dd>
          </div>
          <div class="surface-muted p-3">
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
              Project
            </dt>
            <dd class="mt-1 text-sm text-slate-800 dark:text-slate-100">
              {{ projectOf(selected) }}
            </dd>
          </div>
          <div class="surface-muted p-3">
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
              Environment
            </dt>
            <dd class="mt-1 text-sm text-slate-800 dark:text-slate-100">
              {{ environmentOf(selected) }}
            </dd>
          </div>
          <div class="surface-muted p-3">
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
              Gateway connection
            </dt>
            <dd class="mt-1 text-sm text-slate-800 dark:text-slate-100">
              {{ gatewayNameOf(selected) }}
            </dd>
          </div>
          <div class="surface-muted p-3">
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
              Service
            </dt>
            <dd class="mt-1 text-sm text-slate-800 dark:text-slate-100">
              {{ serviceOf(selected) }}
            </dd>
          </div>
          <div class="surface-muted p-3">
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
              First discovered
            </dt>
            <dd class="mt-1 text-sm text-slate-800 dark:text-slate-100">
              {{ formatDateTime(firstDiscoveredOf(selected)) }}
            </dd>
          </div>
          <div class="surface-muted p-3">
            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
              Last discovered
            </dt>
            <dd class="mt-1 text-sm text-slate-800 dark:text-slate-100">
              {{ formatDateTime(lastDiscoveredOf(selected)) }}
            </dd>
          </div>
        </dl>

        <section>
          <h4 class="text-sm font-semibold text-slate-900 dark:text-white">
            Categories
          </h4>
          <div v-if="categories.length" class="mt-2 space-y-2">
            <div
              v-for="(category, index) in categories"
              :key="`${category.name}-${index}`"
              class="surface-muted p-3"
            >
              <div class="flex flex-wrap items-center gap-2">
                <Tag :value="category.name" severity="info" />
                <Tag
                  v-if="categoryConfidence(category)"
                  :value="`Confidence: ${categoryConfidence(category)}`"
                  severity="secondary"
                />
                <Tag
                  v-if="category.source"
                  :value="titleCase(category.source)"
                  severity="secondary"
                />
              </div>
              <p v-if="category.reasoning" class="mt-2 text-xs text-slate-600 dark:text-slate-300">
                {{ category.reasoning }}
              </p>
            </div>
          </div>
          <p v-else class="mt-2 text-sm text-slate-500 dark:text-slate-400">
            No categories were returned for this API.
          </p>
        </section>

        <section>
          <h4 class="text-sm font-semibold text-slate-900 dark:text-white">
            Applicable tests
          </h4>
          <div v-if="applicableTests.length" class="mt-2 flex flex-wrap gap-2">
            <Tag
              v-for="(test, index) in applicableTests"
              :key="`${testLabel(test)}-${index}`"
              :value="testCategory(test) ? `${testLabel(test)} · ${testCategory(test)}` : testLabel(test)"
              severity="secondary"
            />
          </div>
          <pre v-else-if="testProfile" class="mono-block mt-2">{{ prettyJson(testProfile) }}</pre>
          <p v-else class="mt-2 text-sm text-slate-500 dark:text-slate-400">
            No test profile has been returned for this API yet.
          </p>
        </section>

        <section>
          <h4 class="text-sm font-semibold text-slate-900 dark:text-white">
            Plugins
          </h4>
          <pre v-if="pluginsConfig" class="mono-block mt-2">{{
            prettyJson(redactSensitive(pluginsConfig))
          }}</pre>
          <p v-else class="mt-2 text-sm text-slate-500 dark:text-slate-400">
            No plugin data was returned for this API.
          </p>
        </section>

        <section>
          <h4 class="text-sm font-semibold text-slate-900 dark:text-white">
            Upstream configuration
          </h4>
          <pre v-if="upstreamConfig" class="mono-block mt-2">{{
            prettyJson(redactSensitive(upstreamConfig))
          }}</pre>
          <p v-else class="mt-2 text-sm text-slate-500 dark:text-slate-400">
            No upstream configuration was returned for this API.
          </p>
        </section>

        <section>
          <h4 class="text-sm font-semibold text-slate-900 dark:text-white">
            Raw gateway configuration summary
          </h4>
          <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
            Rendered from the API response. Sensitive-looking fields are redacted client-side.
          </p>
          <pre v-if="rawGatewayConfig" class="mono-block mt-2">{{
            prettyJson(redactSensitive(rawGatewayConfig))
          }}</pre>
          <p v-else class="mt-2 text-sm text-slate-500 dark:text-slate-400">
            The API did not include a raw gateway configuration for this record.
          </p>
        </section>
      </div>

      <div v-else class="flex items-center justify-center py-12">
        <ProgressSpinner style="width: 34px; height: 34px" stroke-width="4" />
      </div>
    </Drawer>
  </div>
</template>
