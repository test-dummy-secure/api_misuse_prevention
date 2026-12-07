<script setup>
import { onMounted, reactive, ref, watch } from 'vue'
import Button from 'primevue/button'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import Password from 'primevue/password'
import ProgressSpinner from 'primevue/progressspinner'
import Select from 'primevue/select'
import Tag from 'primevue/tag'
import { useConfirm } from 'primevue/useconfirm'
import { useToast } from 'primevue/usetoast'
import { useAutoRefresh } from '../composables/useAutoRefresh'
import {
  createGatewayConnection,
  deleteGatewayConnection,
  listGatewayCapabilities,
  listGatewayConnections,
  listSyncRuns,
  syncGatewayConnection,
  testGatewayConnection,
  updateGatewayConnection,
} from '../services/gateways'
import { listEnvironments, listProjects } from '../services/projects'
import {
  formatDateTime,
  getErrorMessage,
  prettyJson,
  redactSensitive,
  safeDisplayUrl,
  statusSeverity,
  titleCase,
} from '../services/helpers'

const toast = useToast()
const confirm = useConfirm()

const connections = ref([])
const loading = ref(true)
const error = ref('')

const projects = ref([])
const projectsLoading = ref(false)

const createVisible = ref(false)
const creating = ref(false)
const createError = ref('')
const editingId = ref(null)
const pendingEnvironmentId = ref(null)
const apiKeyReadonly = ref(true)
const formEnvironments = ref([])
const formEnvironmentsLoading = ref(false)
const environmentNames = reactive({})
const loadedEnvProjectIds = new Set()

const form = reactive({
  name: '',
  type: 'apisix',
  management_url: '',
  auth_type: 'api_key',
  api_key: '',
  access_key_id: '',
  secret_access_key: '',
  session_token: '',
  region: 'ap-south-1',
  api_id: '',
  stage: '$default',
  project_id: null,
  environment_id: null,
})

const testingId = ref(null)
const syncingId = ref(null)
const lastSyncResult = ref(null)

const historyVisible = ref(false)
const historyConnection = ref(null)
const syncRuns = ref([])
const historyLoading = ref(false)
const historyError = ref('')

const gatewayCapabilities = ref([])
const gatewayTypeOptions = ref([{ label: 'Apache APISIX', value: 'apisix', implemented: true, status: 'implemented' }])

function authTypeOptionsFor(type) {
  if (type === 'aws_api_gateway') {
    return [{ label: 'AWS Access Key (SigV4)', value: 'aws_access_key' }]
  }
  return [{ label: 'API key (X-API-KEY)', value: 'api_key' }]
}

function isAwsType(type = form.type) {
  return type === 'aws_api_gateway'
}

watch(createVisible, (visible) => {
  if (!visible) {
    form.api_key = ''
    form.access_key_id = ''
    form.secret_access_key = ''
    form.session_token = ''
    createError.value = ''
    editingId.value = null
    pendingEnvironmentId.value = null
  }
  apiKeyReadonly.value = true
})

watch(
  () => form.type,
  (type) => {
    const options = authTypeOptionsFor(type)
    form.auth_type = options[0]?.value || 'api_key'
    if (type === 'aws_api_gateway') {
      if (!form.management_url || form.management_url.includes('apisix')) {
        form.management_url = form.region ? `https://apigateway.${form.region}.amazonaws.com` : ''
      }
      if (!form.stage) form.stage = '$default'
      if (!form.region) form.region = 'ap-south-1'
    }
  },
)

watch(
  () => form.region,
  (region) => {
    if (isAwsType() && region) {
      const derived = `https://apigateway.${region}.amazonaws.com`
      if (!form.management_url || form.management_url.startsWith('https://apigateway.')) {
        form.management_url = derived
      }
    }
  },
)

watch(
  () => form.project_id,
  async (projectId) => {
    createError.value = ''
    form.environment_id = null
    formEnvironments.value = []

    if (!projectId) return

    formEnvironmentsLoading.value = true
    try {
      formEnvironments.value = await listEnvironments(projectId)
      if (pendingEnvironmentId.value) {
        const exists = formEnvironments.value.some((e) => String(e.id) === String(pendingEnvironmentId.value))
        form.environment_id = exists ? pendingEnvironmentId.value : null
        pendingEnvironmentId.value = null
      }
    } catch (requestError) {
      createError.value = getErrorMessage(
        requestError,
        'Unable to load environments for the selected project.',
      )
    } finally {
      formEnvironmentsLoading.value = false
    }
  },
)

function projectLabel(row) {
  if (row.project?.name || row.project_name) {
    return row.project?.name || row.project_name
  }
  const project = projects.value.find((item) => String(item.id) === String(row.project_id))
  if (project) return project.name
  if (row.project_id) return `Project #${row.project_id}`
  return '—'
}

function environmentLabel(row) {
  if (row.environment?.name || row.environment_name) {
    return row.environment?.name || row.environment_name
  }
  if (row.environment_id && environmentNames[row.environment_id]) {
    return environmentNames[row.environment_id]
  }
  if (row.environment_id) return `Environment #${row.environment_id}`
  return '—'
}

async function loadEnvironmentLabels(rows, { force = false } = {}) {
  const projectIds = [
    ...new Set(rows.map((row) => row.project_id).filter((id) => id !== null && id !== undefined)),
  ].filter((id) => force || !loadedEnvProjectIds.has(String(id)))

  await Promise.allSettled(
    projectIds.map(async (projectId) => {
      try {
        const environments = await listEnvironments(projectId)
        environments.forEach((environment) => {
          environmentNames[environment.id] = environment.name
        })
        loadedEnvProjectIds.add(String(projectId))
      } catch {
        // skip failed project label load; will retry on next force/manual load
      }
    }),
  )
}

async function loadConnections({ silent = false } = {}) {
  if (!silent) loading.value = true
  error.value = ''
  try {
    connections.value = await listGatewayConnections()
    void loadEnvironmentLabels(connections.value)
  } catch (requestError) {
    error.value = getErrorMessage(requestError, 'Unable to load gateway connections.')
    if (!silent) {
      toast.add({
        severity: 'error',
        summary: 'Gateway connections unavailable',
        detail: error.value,
        life: 6000,
      })
    }
  } finally {
    if (!silent) loading.value = false
  }
}

async function loadProjects() {
  projectsLoading.value = true
  try {
    projects.value = await listProjects()
  } catch (requestError) {
    toast.add({
      severity: 'error',
      summary: 'Projects unavailable',
      detail: getErrorMessage(requestError, 'Unable to load projects for gateway setup.'),
      life: 6000,
    })
  } finally {
    projectsLoading.value = false
  }
}

async function loadGatewayCapabilities() {
  try {
    const catalog = await listGatewayCapabilities()
    gatewayCapabilities.value = catalog
    gatewayTypeOptions.value = catalog.map((item) => ({
      label: `${item.label}${item.implemented ? '' : ' (planned)'}`,
      value: item.type,
      implemented: !!item.implemented,
      disabled: !item.implemented,
      status: item.status,
      description: item.description,
    }))
    const implemented = gatewayTypeOptions.value.find((o) => o.implemented)
    if (implemented) form.type = implemented.value
  } catch (requestError) {
    toast.add({
      severity: 'warn',
      summary: 'Gateway catalog unavailable',
      detail: getErrorMessage(requestError, 'Using built-in gateway types.'),
      life: 5000,
    })
  }
}

function openCreateDialog() {
  editingId.value = null
  pendingEnvironmentId.value = null
  form.name = ''
  form.type = gatewayTypeOptions.value.find((o) => o.implemented)?.value || 'apisix'
  form.management_url = ''
  form.auth_type = authTypeOptionsFor(form.type)[0]?.value || 'api_key'
  form.api_key = ''
  form.access_key_id = ''
  form.secret_access_key = ''
  form.session_token = ''
  form.region = 'ap-south-1'
  form.api_id = ''
  form.stage = '$default'
  form.project_id = null
  form.environment_id = null
  formEnvironments.value = []
  createError.value = ''
  createVisible.value = true
}

async function openEditDialog(connection) {
  editingId.value = connection.id
  createError.value = ''
  form.name = connection.name || ''
  form.type = connection.type || 'apisix'
  form.management_url = connection.management_url || ''
  form.auth_type = connection.auth_type || (isAwsType(connection.type) ? 'aws_access_key' : 'api_key')
  form.api_key = ''
  form.access_key_id = ''
  form.secret_access_key = ''
  form.session_token = ''
  const settings = connection.settings || {}
  form.region = settings.region || 'ap-south-1'
  form.api_id = settings.api_id || ''
  form.stage = settings.stage || '$default'
  formEnvironments.value = []
  form.environment_id = null
  pendingEnvironmentId.value = connection.environment_id ?? null

  const projectId = connection.project_id ?? null
  const projectChanged = String(form.project_id) !== String(projectId)
  form.project_id = projectId
  createVisible.value = true

  if (!projectChanged && projectId) {
    formEnvironmentsLoading.value = true
    try {
      formEnvironments.value = await listEnvironments(projectId)
      const exists = formEnvironments.value.some((e) => String(e.id) === String(pendingEnvironmentId.value))
      form.environment_id = exists ? pendingEnvironmentId.value : null
      pendingEnvironmentId.value = null
    } catch (requestError) {
      createError.value = getErrorMessage(requestError, 'Unable to load environments for the selected project.')
    } finally {
      formEnvironmentsLoading.value = false
    }
  }
}

async function submitConnection() {
  createError.value = ''

  if (!form.name.trim()) {
    createError.value = 'Connection name is required.'
    return
  }
  if (!isAwsType() && !form.management_url.trim()) {
    createError.value = 'Management URL is required.'
    return
  }
  if (!form.project_id) {
    createError.value = 'Select a project.'
    return
  }
  if (!form.environment_id) {
    createError.value = 'Select an environment.'
    return
  }
  if (!isAwsType() && !editingId.value && !form.api_key.trim()) {
    createError.value = 'API key is required for APISIX Admin API authentication.'
    return
  }
  if (isAwsType()) {
    if (!form.region.trim()) {
      createError.value = 'AWS region is required.'
      return
    }
    if (!form.api_id.trim()) {
      createError.value = 'AWS API ID is required.'
      return
    }
    if (!editingId.value && !form.access_key_id.trim()) {
      createError.value = 'AWS access key ID is required.'
      return
    }
    if (!editingId.value && !form.secret_access_key.trim()) {
      createError.value = 'AWS secret access key is required.'
      return
    }
  }

  creating.value = true
  try {
    const payload = {
      name: form.name.trim(),
      type: form.type,
      management_url: form.management_url.trim() || (isAwsType() ? `https://apigateway.${form.region.trim()}.amazonaws.com` : ''),
      auth_type: form.auth_type,
      project_id: form.project_id,
      environment_id: form.environment_id,
    }

    if (isAwsType()) {
      payload.settings = {
        region: form.region.trim(),
        api_id: form.api_id.trim(),
        stage: form.stage.trim() || '$default',
        protocol_type: 'http_v2',
      }
      if (form.access_key_id.trim()) payload.access_key_id = form.access_key_id.trim()
      if (form.secret_access_key.trim()) payload.secret_access_key = form.secret_access_key
      if (form.session_token.trim()) payload.session_token = form.session_token
    } else if (form.api_key.trim()) {
      payload.api_key = form.api_key
    }

    if (editingId.value) {
      await updateGatewayConnection(editingId.value, payload)
      toast.add({
        severity: 'success',
        summary: 'Gateway connection updated',
        detail: 'Connection details were saved.',
        life: 4000,
      })
    } else {
      await createGatewayConnection(payload)
      toast.add({
        severity: 'success',
        summary: 'Gateway connection created',
        detail: 'Test the connection before starting discovery.',
        life: 4000,
      })
    }

    createVisible.value = false
    form.api_key = ''
    await loadConnections()
  } catch (requestError) {
    createError.value = getErrorMessage(requestError, editingId.value ? 'Gateway connection could not be updated.' : 'Gateway connection could not be created.')
    toast.add({
      severity: 'error',
      summary: editingId.value ? 'Update connection failed' : 'Create connection failed',
      detail: createError.value,
      life: 7000,
    })
  } finally {
    creating.value = false
  }
}

function connectionError(row) {
  const value = row.last_error ?? row.last_test_error ?? row.error_message ?? row.error
  if (!value) return ''
  return typeof value === 'string' ? value : prettyJson(redactSensitive(value))
}

function displayManagementUrl(row) {
  return safeDisplayUrl(row.management_url) || '—'
}

async function handleTest(connection) {
  testingId.value = connection.id
  try {
    const result = await testGatewayConnection(connection.id)
    const status = String(result?.status || '').toLowerCase()
    const failed =
      result?.success === false || ['failed', 'error', 'unreachable'].includes(status)
    const detail =
      result?.message ||
      result?.error?.message ||
      (typeof result?.error === 'string' ? result.error : '') ||
      (result?.status
        ? `Connection status: ${titleCase(result.status)}`
        : 'The backend accepted the test request but returned no status message.')

    toast.add({
      severity: failed ? 'error' : 'success',
      summary: failed ? 'Connection test failed' : 'Connection test completed',
      detail,
      life: failed ? 8000 : 4500,
    })
    await loadConnections()
  } catch (requestError) {
    toast.add({
      severity: 'error',
      summary: 'Connection test failed',
      detail: getErrorMessage(requestError, 'The backend could not test this connection.'),
      life: 8000,
    })
  } finally {
    testingId.value = null
  }
}

function syncToastSeverity(status) {
  const severity = statusSeverity(status)
  if (severity === 'danger') return 'error'
  if (severity === 'warn') return 'warn'
  if (severity === 'info') return 'info'
  return 'success'
}

async function pollSyncRun(connection, syncRunId) {
  const terminal = new Set(['completed', 'completed_with_warnings', 'failed'])
  for (let i = 0; i < 60; i++) {
    await new Promise((resolve) => setTimeout(resolve, 2000))
    try {
      const runs = await listSyncRuns(connection.id)
      const run = runs.find((r) => String(r.sync_run_id ?? r.id) === String(syncRunId)) || runs[0]
      if (run && terminal.has(String(run.status))) {
        lastSyncResult.value = {
          connectionId: connection.id,
          connectionName: connection.name,
          sync_run_id: syncRunId,
          status: run.status,
        }
        await loadConnections({ silent: true })
        if (historyVisible.value && historyConnection.value?.id === connection.id) {
          await loadSyncRuns({ silent: true })
        }
        const severity = syncToastSeverity(run.status)
        toast.add({
          severity,
          summary: severity === 'error' ? 'Discovery sync failed' : 'Discovery sync completed',
          detail: `Status: ${titleCase(run.status || 'unknown')} · Sync run ID: ${syncRunId ?? '—'}`,
          life: 5000,
        })
        setTimeout(() => {
          if (lastSyncResult.value?.sync_run_id === syncRunId) lastSyncResult.value = null
        }, 4000)
        return
      }
    } catch {
      // ignore transient poll errors
    }
  }
}

async function handleSync(connection) {
  syncingId.value = connection.id
  try {
    const result = await syncGatewayConnection(connection.id)
    lastSyncResult.value = {
      connectionId: connection.id,
      connectionName: connection.name,
      ...result,
    }

    toast.add({
      severity: 'info',
      summary: 'Discovery sync requested',
      detail: `Status: ${titleCase(result?.status || 'unknown')} · Sync run ID: ${
        result?.sync_run_id ?? '—'
      }`,
      life: 3000,
    })

    await loadConnections()
    if (historyVisible.value && historyConnection.value?.id === connection.id) {
      await loadSyncRuns()
    }

    if (result?.sync_run_id) {
      void pollSyncRun(connection, result.sync_run_id)
    }
  } catch (requestError) {
    toast.add({
      severity: 'error',
      summary: 'Sync failed',
      detail: getErrorMessage(requestError, 'The discovery sync could not be started.'),
      life: 8000,
    })
  } finally {
    syncingId.value = null
  }
}

async function openHistory(connection) {
  historyConnection.value = connection
  historyVisible.value = true
  syncRuns.value = []
  historyError.value = ''
  await loadSyncRuns()
}

async function loadSyncRuns({ silent = false } = {}) {
  if (!historyConnection.value) return
  if (!silent) historyLoading.value = true
  historyError.value = ''
  try {
    syncRuns.value = await listSyncRuns(historyConnection.value.id)
  } catch (requestError) {
    historyError.value = getErrorMessage(requestError, 'Unable to load sync history.')
    if (!silent) {
      toast.add({
        severity: 'error',
        summary: 'Sync history unavailable',
        detail: historyError.value,
        life: 6000,
      })
    }
  } finally {
    if (!silent) historyLoading.value = false
  }
}

function confirmConnectionDelete(connection) {
  confirm.require({
    header: 'Delete gateway connection',
    message: `Delete "${connection.name}"? Discovery history linked to this connection may prevent deletion.`,
    icon: 'pi pi-exclamation-triangle',
    rejectProps: { label: 'Cancel', severity: 'secondary', outlined: true },
    acceptProps: { label: 'Delete connection', severity: 'danger' },
    accept: async () => {
      try {
        await deleteGatewayConnection(connection.id)
        toast.add({
          severity: 'success',
          summary: 'Gateway connection deleted',
          detail: connection.name,
          life: 3000,
        })
        if (historyConnection.value?.id === connection.id) {
          historyVisible.value = false
        }
        await loadConnections()
      } catch (requestError) {
        toast.add({
          severity: 'error',
          summary: 'Delete failed',
          detail: getErrorMessage(requestError, 'Gateway connection could not be deleted.'),
          life: 7000,
        })
      }
    },
  })
}

function statsPreview(row) {
  const stats = row.stats_json ?? row.stats
  if (!stats) return '—'
  if (typeof stats === 'string') return stats
  if (typeof stats === 'object') {
    const parts = Object.entries(stats).map(([key, value]) => {
      const rendered = value && typeof value === 'object' ? JSON.stringify(value) : String(value)
      return `${titleCase(key)}: ${rendered}`
    })
    return parts.length ? parts.join(' · ') : '—'
  }
  return String(stats)
}

function errorPreview(row) {
  const value = row.error_json ?? row.error ?? row.error_message
  if (!value) return ''
  if (typeof value === 'string') return value
  return prettyJson(redactSensitive(value))
}

function selectedGatewayCapability() {
  return gatewayCapabilities.value.find((item) => item.type === form.type) || null
}

onMounted(async () => {
  await Promise.allSettled([loadConnections(), loadProjects(), loadGatewayCapabilities()])
})
useAutoRefresh(() => {
  loadConnections({ silent: true })
  if (historyVisible.value) loadSyncRuns({ silent: true })
})
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
      <div>
        <h2 class="page-heading">Gateway Connections</h2>
        <p class="page-subheading">
          Configure read-only gateway management access, validate connectivity and run discovery.
        </p>
      </div>
      <div class="flex gap-2">
        <Button label="New connection" icon="pi pi-plus" @click="openCreateDialog" />
      </div>
    </div>

    <Message v-if="error" severity="error" :closable="false">
      <span>{{ error }}</span>
    </Message>

    <Message v-if="lastSyncResult" severity="info" :closable="false">
      <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="flex flex-wrap items-center gap-2 text-sm">
          <span>
            Sync request for
            <span class="font-semibold">{{ lastSyncResult.connectionName }}</span>
          </span>
          <Tag
            :value="titleCase(lastSyncResult.status || 'unknown')"
            :severity="statusSeverity(lastSyncResult.status)"
          />
          <span class="text-slate-500 dark:text-slate-400">
            Sync run ID: <code class="font-mono">{{ lastSyncResult.sync_run_id ?? '—' }}</code>
          </span>
        </div>
        <Button
          icon="pi pi-times"
          size="small"
          text
          severity="secondary"
          aria-label="Dismiss sync result"
          @click="lastSyncResult = null"
        />
      </div>
    </Message>

    <section class="surface-card overflow-hidden">
      <DataTable
        :value="connections"
        data-key="id"
        size="small"
        striped-rows
        :loading="loading"
        scrollable
      >
        <Column header="Connection">
          <template #body="{ data }">
            <div class="min-w-0">
              <div class="flex flex-wrap items-center gap-2">
                <p class="font-medium text-slate-900 dark:text-white">{{ data.name }}</p>
                <Tag :value="String(data.type || 'unknown').toUpperCase()" severity="secondary" />
              </div>
              <p
                class="mt-0.5 max-w-[22rem] truncate font-mono text-xs text-slate-500 dark:text-slate-400"
                :title="displayManagementUrl(data)"
              >
                {{ displayManagementUrl(data) }}
              </p>
              <p
                v-if="connectionError(data)"
                class="mt-1 max-w-[22rem] truncate text-xs text-red-600 dark:text-red-400"
                :title="connectionError(data)"
              >
                {{ connectionError(data) }}
              </p>
            </div>
          </template>
        </Column>
        <Column header="Project / Environment" style="min-width: 12rem">
          <template #body="{ data }">
            <p class="text-sm text-slate-700 dark:text-slate-200">{{ projectLabel(data) }}</p>
            <p class="text-xs text-slate-500 dark:text-slate-400">{{ environmentLabel(data) }}</p>
          </template>
        </Column>
        <Column header="Status" style="width: 8.5rem">
          <template #body="{ data }">
            <Tag
              :value="titleCase(data.status || 'unknown')"
              :severity="statusSeverity(data.status)"
            />
          </template>
        </Column>
        <Column header="Last sync" style="width: 11rem">
          <template #body="{ data }">
            <span class="text-sm text-slate-600 dark:text-slate-300">
              {{ formatDateTime(data.last_sync_at) }}
            </span>
          </template>
        </Column>
        <Column header="Actions" style="min-width: 18rem">
          <template #body="{ data }">
            <div class="table-actions">
              <Button
                label="Test"
                icon="pi pi-bolt"
                size="small"
                severity="secondary"
                outlined
                :loading="testingId === data.id"
                :disabled="testingId === data.id || syncingId === data.id"
                @click="handleTest(data)"
              />
              <Button
                label="Sync"
                icon="pi pi-sync"
                size="small"
                :loading="syncingId === data.id"
                :disabled="testingId === data.id || syncingId === data.id"
                @click="handleSync(data)"
              />
              <Button
                label="History"
                icon="pi pi-history"
                size="small"
                severity="secondary"
                text
                @click="openHistory(data)"
              />
              <Button
                label="Edit"
                icon="pi pi-pencil"
                size="small"
                severity="secondary"
                text
                @click="openEditDialog(data)"
              />
              <Button
                icon="pi pi-trash"
                size="small"
                severity="danger"
                text
                aria-label="Delete gateway connection"
                @click="confirmConnectionDelete(data)"
              />
            </div>
          </template>
        </Column>

        <template #empty>
          <div class="empty-state">
            <div class="empty-state-icon">
              <i class="pi pi-link"></i>
            </div>
            <p class="text-sm font-medium text-slate-700 dark:text-slate-200">
              No gateway connections
            </p>
            <p class="mt-1 max-w-md text-sm text-slate-500 dark:text-slate-400">
              Add a gateway management connection (APISIX or AWS API Gateway) to discover routes.
              Credentials are stored encrypted by the backend and never returned to this page.
            </p>
            <Button
              label="Add gateway connection"
              icon="pi pi-plus"
              class="mt-5"
              @click="openCreateDialog"
            />
          </div>
        </template>
      </DataTable>
    </section>

    <Dialog
      v-model:visible="createVisible"
      modal
      :header="editingId ? 'Edit gateway connection' : 'New gateway connection'"
      :style="{ width: '38rem' }"
      :breakpoints="{ '768px': '95vw' }"
      :draggable="false"
    >
      <Message v-if="createError" severity="error" :closable="false" class="mb-4">
        {{ createError }}
      </Message>

      <Message
        v-if="!projectsLoading && projects.length === 0"
        severity="warn"
        :closable="false"
        class="mb-4"
      >
        Create a project with at least one environment before adding a gateway connection.
      </Message>

      <form class="space-y-4" autocomplete="off" @submit.prevent="submitConnection">
        <!-- Decoy fields to reduce browser autofill of saved login credentials -->
        <input type="text" name="username" autocomplete="username" tabindex="-1" aria-hidden="true" style="position:absolute;opacity:0;height:0;width:0;pointer-events:none" />
        <input type="password" name="password" autocomplete="current-password" tabindex="-1" aria-hidden="true" style="position:absolute;opacity:0;height:0;width:0;pointer-events:none" />
        <div>
          <label for="connection-name" class="field-label">Connection name</label>
          <InputText
            id="connection-name"
            v-model="form.name"
            class="w-full"
            placeholder="e.g. Production APISIX"
            :disabled="creating"
          />
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label for="gateway-type" class="field-label">Gateway type</label>
            <Select
              v-model="form.type"
              input-id="gateway-type"
              :options="gatewayTypeOptions"
              option-label="label"
              option-value="value"
              option-disabled="disabled"
              class="w-full"
              :disabled="creating"
            >
              <template #option="{ option }">
                <div class="flex w-full items-center justify-between gap-2">
                  <span>{{ option.label }}</span>
                  <Tag v-if="!option.implemented" value="Planned" severity="warn" />
                </div>
              </template>
            </Select>
            <p v-if="selectedGatewayCapability()" class="field-hint">
              {{ selectedGatewayCapability().description }}
              <span v-if="!selectedGatewayCapability().implemented"> Live discovery is not implemented yet for this type; APISIX is currently supported.</span>
            </p>
          </div>
          <div>
            <label for="auth-type" class="field-label">Authentication type</label>
            <Select
              v-model="form.auth_type"
              input-id="auth-type"
              :options="authTypeOptionsFor(form.type)"
              option-label="label"
              option-value="value"
              class="w-full"
              :disabled="creating"
            />
          </div>
        </div>

        <div>
          <label for="management-url" class="field-label">Management URL <span v-if="isAwsType()" class="text-slate-400">(optional)</span></label>
          <InputText
            id="management-url"
            v-model="form.management_url"
            class="w-full font-mono"
            :placeholder="isAwsType() ? 'https://apigateway.ap-south-1.amazonaws.com' : 'http://apisix-admin:9180'"
            autocomplete="off"
            name="gateway-management-url"
            :disabled="creating"
          />
          <p class="field-hint">
            {{ isAwsType()
              ? 'AWS control-plane endpoint (auto-derived from region). No gateway traffic is proxied.'
              : 'Read-only APISIX Admin API base URL. No gateway traffic is proxied.' }}
          </p>
        </div>

        <div v-if="!isAwsType()">
          <label for="api-key" class="field-label">API key <span v-if="editingId" class="text-slate-400">(leave blank to keep existing)</span></label>
          <Password
            v-model="form.api_key"
            input-id="api-key"
            name="gateway-api-key-token"
            :feedback="false"
            toggle-mask
            autocomplete="new-password"
            :placeholder="editingId ? 'Leave blank to keep existing key' : 'X-API-KEY value'"
            class="w-full"
            input-class="w-full"
            :disabled="creating"
            :pt="{ pcInputText: { root: { readonly: apiKeyReadonly, onFocus: () => { apiKeyReadonly = false } } } }"
          />
          <p class="field-hint">
            {{ editingId ? 'Only enter a new key if you want to replace the stored credential.' : 'Sent once to the backend and stored encrypted. It is never displayed after save.' }}
          </p>
        </div>

        <template v-else>
          <div class="grid gap-4 sm:grid-cols-2">
            <div>
              <label for="aws-region" class="field-label">AWS region</label>
              <InputText id="aws-region" v-model="form.region" class="w-full font-mono" placeholder="ap-south-1" :disabled="creating" />
            </div>
            <div>
              <label for="aws-api-id" class="field-label">API ID</label>
              <InputText id="aws-api-id" v-model="form.api_id" class="w-full font-mono" placeholder="e.g. abcd1234ef" :disabled="creating" />
            </div>
          </div>
          <div>
            <label for="aws-stage" class="field-label">Stage</label>
            <InputText id="aws-stage" v-model="form.stage" class="w-full font-mono" placeholder="$default" :disabled="creating" />
            <p class="field-hint">HTTP API stage name (default: <code>$default</code>).</p>
          </div>
          <div>
            <label for="aws-access-key" class="field-label">Access Key ID <span v-if="editingId" class="text-slate-400">(leave blank to keep existing)</span></label>
            <InputText
              id="aws-access-key"
              v-model="form.access_key_id"
              class="w-full font-mono"
              autocomplete="off"
              name="aws-access-key-id"
              :placeholder="editingId ? 'Leave blank to keep existing' : 'e.g. AKIAIOSFODNN7EXAMPLE'"
              :disabled="creating"
            />
          </div>
          <div>
            <label for="aws-secret-key" class="field-label">Secret Access Key <span v-if="editingId" class="text-slate-400">(leave blank to keep existing)</span></label>
            <Password
              v-model="form.secret_access_key"
              input-id="aws-secret-key"
              name="aws-secret-access-key"
              :feedback="false"
              toggle-mask
              autocomplete="new-password"
              :placeholder="editingId ? 'Leave blank to keep existing' : 'e.g. wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'"
              class="w-full"
              input-class="w-full"
              :disabled="creating"
              :pt="{ pcInputText: { root: { readonly: apiKeyReadonly, onFocus: () => { apiKeyReadonly = false } } } }"
            />
          </div>
          <div>
            <label for="aws-session-token" class="field-label">Session Token <span class="text-slate-400">(optional)</span></label>
            <Password
              v-model="form.session_token"
              input-id="aws-session-token"
              name="aws-session-token"
              :feedback="false"
              toggle-mask
              autocomplete="new-password"
              :placeholder="editingId ? 'Leave blank to keep existing' : 'e.g. IQoJb3JpZ2luX2VjE... (temporary only)'"
              class="w-full"
              input-class="w-full"
              :disabled="creating"
              :pt="{ pcInputText: { root: { readonly: apiKeyReadonly, onFocus: () => { apiKeyReadonly = false } } } }"
            />
            <p class="field-hint">Credentials are stored encrypted and never displayed after save. Use read-only IAM permissions (apigateway:GET).</p>
          </div>
        </template>

        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label for="connection-project" class="field-label">Project</label>
            <Select
              v-model="form.project_id"
              input-id="connection-project"
              :options="projects"
              option-label="name"
              option-value="id"
              placeholder="Select project"
              filter
              class="w-full"
              :loading="projectsLoading"
              :disabled="creating || projectsLoading"
            />
          </div>
          <div>
            <label for="connection-environment" class="field-label">Environment</label>
            <Select
              v-model="form.environment_id"
              input-id="connection-environment"
              :options="formEnvironments"
              option-label="name"
              option-value="id"
              :placeholder="form.project_id ? 'Select environment' : 'Select a project first'"
              class="w-full"
              :loading="formEnvironmentsLoading"
              :disabled="creating || !form.project_id || formEnvironmentsLoading"
            />
          </div>
        </div>
        <p v-if="form.project_id && !formEnvironmentsLoading && formEnvironments.length === 0" class="field-hint">
          This project has no environments. Add one from the Projects page first.
        </p>
      </form>

      <template #footer>
        <div class="flex justify-end gap-2">
          <Button
            label="Cancel"
            severity="secondary"
            outlined
            :disabled="creating"
            @click="createVisible = false"
          />
          <Button
            :label="editingId ? 'Save changes' : 'Create connection'"
            :icon="editingId ? 'pi pi-check' : 'pi pi-plus'"
            :loading="creating"
            :disabled="creating"
            @click="submitConnection"
          />
        </div>
      </template>
    </Dialog>

    <Dialog
      v-model:visible="historyVisible"
      modal
      :header="historyConnection ? `Sync history · ${historyConnection.name}` : 'Sync history'"
      :style="{ width: '68rem', maxWidth: '96vw' }"
      :breakpoints="{ '768px': '96vw' }"
      :draggable="false"
    >
      <div class="space-y-4">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <p class="text-sm text-slate-500 dark:text-slate-400">
            Discovery sync runs returned by the backend for this connection.
          </p>

        </div>

        <Message v-if="historyError" severity="error" :closable="false">
          <span>{{ historyError }}</span>
        </Message>

        <div v-if="historyLoading && !syncRuns.length" class="flex items-center justify-center py-12">
          <ProgressSpinner style="width: 34px; height: 34px" stroke-width="4" />
        </div>

        <DataTable
          v-else
          :value="syncRuns"
          data-key="id"
          size="small"
          striped-rows
          :loading="historyLoading"
          scrollable
        >
          <Column header="Run" style="width: 7rem">
            <template #body="{ data }">
              <span class="font-mono text-xs text-slate-600 dark:text-slate-300">
                #{{ data.sync_run_id ?? data.id ?? '—' }}
              </span>
            </template>
          </Column>
          <Column header="Status" style="width: 8.5rem">
            <template #body="{ data }">
              <Tag
                :value="titleCase(data.status || 'unknown')"
                :severity="statusSeverity(data.status)"
              />
            </template>
          </Column>
          <Column header="Started" style="width: 11rem">
            <template #body="{ data }">
              <span class="text-sm text-slate-600 dark:text-slate-300">
                {{ formatDateTime(data.started_at || data.created_at) }}
              </span>
            </template>
          </Column>
          <Column header="Completed" style="width: 11rem">
            <template #body="{ data }">
              <span class="text-sm text-slate-600 dark:text-slate-300">
                {{ formatDateTime(data.completed_at) }}
              </span>
            </template>
          </Column>
          <Column header="Stats">
            <template #body="{ data }">
              <p
                class="max-w-[18rem] truncate text-xs text-slate-600 dark:text-slate-300"
                :title="statsPreview(data)"
              >
                {{ statsPreview(data) }}
              </p>
            </template>
          </Column>
          <Column header="Error">
            <template #body="{ data }">
              <p
                v-if="errorPreview(data)"
                class="max-w-[16rem] truncate text-xs text-red-600 dark:text-red-400"
                :title="errorPreview(data)"
              >
                {{ errorPreview(data) }}
              </p>
              <span v-else class="text-xs text-slate-400 dark:text-slate-500">—</span>
            </template>
          </Column>

          <template #empty>
            <div class="empty-state !py-8">
              <div class="empty-state-icon">
                <i class="pi pi-history"></i>
              </div>
              <p class="text-sm font-medium text-slate-700 dark:text-slate-200">
                No sync runs yet
              </p>
              <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                Run a discovery sync from the connections table to create the first run.
              </p>
            </div>
          </template>
        </DataTable>
      </div>
    </Dialog>
  </div>
</template>
