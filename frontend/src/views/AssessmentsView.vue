<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import Button from 'primevue/button'
import Card from 'primevue/card'
import Dropdown from 'primevue/dropdown'
import InputNumber from 'primevue/inputnumber'
import MultiSelect from 'primevue/multiselect'
import Checkbox from 'primevue/checkbox'
import Message from 'primevue/message'
import ProgressSpinner from 'primevue/progressspinner'
import Tag from 'primevue/tag'
import { useToast } from 'primevue/usetoast'
import { useAutoRefresh } from '../composables/useAutoRefresh'
import { listProjects, listEnvironments, getProjectCoverage } from '../services/projects'
import { listDiscoveredApis } from '../services/discoveredApis'
import {
  listAssessmentCredentials,
  createAssessmentCredential,
  deleteAssessmentCredential,
} from '../services/assessmentCredentials'
import {
  cancelAssessmentRun,
  createAssessmentRun,
  downloadProjectReport,
  generateProjectReport,
  getAssessmentRun,
  listAssessmentRuns,
  retryAssessmentRun,
  startAssessmentRun,
} from '../services/assessments'
import { getErrorMessage } from '../services/helpers'

const toast = useToast()
const runs = ref([])
const projects = ref([])
const environments = ref([])
const apis = ref([])
const credentials = ref([])
const coverage = ref(null)
const coverageLoading = ref(false)
const loading = ref(false)
const projectId = ref(null)
const environmentId = ref(null)
const apiIds = ref([])
const credentialId = ref(null)
const secondaryCredentialId = ref(null)
const forbiddenCredentialId = ref(null)
const bolaObjectId = ref('')
const bolaExpectDenied = ref(false)
const bflaExpectDenied = ref(false)
const requiredRole = ref('')
const approved = ref(false)
const allowHttp = ref(false)
const maxRequests = ref(20)
const rateLimit = ref(2)
const engine = ref('custom')
const mode = ref('safe_active')
const modeOptions = [
  { label: 'Safe active (default, read-only)', value: 'safe_active', description: 'Sends only GET/HEAD/OPTIONS probes using the credentials you select. No writes or destructive requests.' },
  { label: 'Passive (gateway metadata only)', value: 'passive', description: 'Sends no requests to the target. Reviews gateway route policy metadata already collected during discovery. Active-testing authorization is not required.' },
]
const modeHelp = computed(() => modeOptions.find((option) => option.value === mode.value)?.description || '')
const topRiskApis = computed(() => (coverage.value?.apis || [])
  .filter((api) => (api.tests?.total || 0) > 0)
  .slice()
  .sort((a, b) => (b.risk_score || 0) - (a.risk_score || 0))
  .slice(0, 5))
const engineOptions = [
  { label: 'Custom worker checks', value: 'custom' },
  { label: 'OWASP ZAP passive scan', value: 'zap' },
  { label: 'OWASP ZAP active scan (intrusive)', value: 'zap_active' },
  { label: 'All scans (Custom + ZAP passive + ZAP active)', value: 'all' },
]
const showCredentialForm = ref(false)
const credSaving = ref(false)
const credForm = ref({ name: '', auth_type: 'api_key_header', header_name: 'x-api-key', secret: '', description: '' })
const credTypeOptions = [
  { label: 'API Key / Custom Header', value: 'api_key_header' },
  { label: 'Bearer Token', value: 'bearer' },
  { label: 'Basic Auth (user:pass)', value: 'basic' },
]

const activePollRunId = ref(null)
let pollTimer = null
const isPolling = computed(() => activePollRunId.value !== null)
const activePollRun = computed(() => runs.value.find((r) => r.id === activePollRunId.value) || null)

function stopPolling() {
  if (pollTimer) {
    clearInterval(pollTimer)
    pollTimer = null
  }
  activePollRunId.value = null
}

async function pollRun(runId) {
  try {
    const run = await getAssessmentRun(runId)
    const status = run?.status
    if (['completed', 'failed', 'cancelled'].includes(status)) {
      stopPolling()
      await loadRuns()
      await loadCoverage()
      toast.add({
        severity: status === 'completed' ? 'success' : status === 'failed' ? 'error' : 'warn',
        summary: `Assessment #${runId} ${status}`,
        detail: status === 'completed' ? 'The test run finished. Results are now available.' : `The test run ended with status: ${status}.`,
        life: 5000,
      })
      return
    }
    // Update only the polled run in-place to avoid full-list refresh flicker/loop
    const idx = runs.value.findIndex((r) => r.id === runId)
    if (idx !== -1 && run) {
      runs.value[idx] = { ...runs.value[idx], ...run }
    }
  } catch (error) {
    // keep polling on transient errors, but avoid spamming toasts
    console.warn('Assessment poll failed', error)
  }
}

function startPollingForRun(runId) {
  if (!runId) return
  if (activePollRunId.value === runId && pollTimer) return
  stopPolling()
  activePollRunId.value = runId
  pollRun(runId)
  pollTimer = setInterval(() => pollRun(runId), 3000)
}

async function loadProjects() {
  projects.value = await listProjects()
}

async function loadRuns({ silent = false } = {}) {
  try {
    const data = await listAssessmentRuns()
    runs.value = Array.isArray(data?.data) ? data.data : (Array.isArray(data) ? data : [])
  } catch (error) {
    if (!silent) {
      toast.add({ severity: 'error', summary: 'Failed to load assessments', detail: getErrorMessage(error), life: 6000 })
    }
  }
}

async function loadCredentials() {
  if (!projectId.value) { credentials.value = []; return }
  try {
    credentials.value = await listAssessmentCredentials(projectId.value)
  } catch (error) {
    credentials.value = []
  }
}

async function loadCoverage() {
  if (!projectId.value) { coverage.value = null; return }
  coverageLoading.value = true
  try {
    coverage.value = await getProjectCoverage(projectId.value)
  } catch (error) {
    coverage.value = null
  } finally {
    coverageLoading.value = false
  }
}

async function saveCredential() {
  if (!projectId.value || !credForm.value.name.trim() || !credForm.value.secret) return
  credSaving.value = true
  try {
    await createAssessmentCredential({
      project_id: projectId.value,
      environment_id: environmentId.value,
      name: credForm.value.name.trim(),
      auth_type: credForm.value.auth_type,
      header_name: credForm.value.auth_type === 'bearer' ? 'Authorization' : (credForm.value.header_name || 'x-api-key'),
      secret: credForm.value.secret,
      description: credForm.value.description || null,
    })
    credForm.value = { name: '', auth_type: 'api_key_header', header_name: 'x-api-key', secret: '', description: '' }
    showCredentialForm.value = false
    await loadCredentials()
    toast.add({ severity: 'success', summary: 'Credential saved', detail: 'Assessment credential stored (secret encrypted).', life: 3500 })
  } catch (error) {
    toast.add({ severity: 'error', summary: 'Credential save failed', detail: getErrorMessage(error), life: 6000 })
  } finally {
    credSaving.value = false
  }
}

async function removeCredential(id) {
  try {
    await deleteAssessmentCredential(id)
    if (credentialId.value === id) credentialId.value = null
    await loadCredentials()
    toast.add({ severity: 'success', summary: 'Credential deleted', life: 2500 })
  } catch (error) {
    toast.add({ severity: 'error', summary: 'Delete failed', detail: getErrorMessage(error), life: 5000 })
  }
}

async function projectChanged() {
  environmentId.value = null
  apiIds.value = []
  credentialId.value = null
  secondaryCredentialId.value = null
  forbiddenCredentialId.value = null
  bolaObjectId.value = ''
  bolaExpectDenied.value = false
  bflaExpectDenied.value = false
  requiredRole.value = ''
  environments.value = projectId.value ? await listEnvironments(projectId.value) : []
  if (projectId.value) {
    const data = await listDiscoveredApis({ project_id: projectId.value, per_page: 100 })
    apis.value = data.items
    await loadCredentials()
    await loadCoverage()
  } else {
    apis.value = []
    credentials.value = []
    coverage.value = null
  }
}

async function createRun() {
  if (!projectId.value || apiIds.value.length === 0) return
  loading.value = true
  try {
    const isZapActive = engine.value === 'zap_active'
    const run = await createAssessmentRun({
      project_id: projectId.value,
      environment_id: environmentId.value,
      assessment_credential_id: credentialId.value,
      secondary_credential_id: secondaryCredentialId.value,
      forbidden_credential_id: forbiddenCredentialId.value,
      bola_object_id: bolaObjectId.value?.trim() || null,
      bola_expect_denied: !!bolaExpectDenied.value,
      bfla_expect_denied: !!bflaExpectDenied.value,
      required_role: requiredRole.value?.trim() || null,
      api_ids: apiIds.value,
      engine: isZapActive ? 'zap' : engine.value,
      mode: mode.value,
      test_keys: isZapActive ? ['zap.active_scan'] : undefined,
      approved: approved.value,
      allow_http: allowHttp.value,
      max_requests: maxRequests.value,
      rate_limit_per_second: rateLimit.value,
    })
    await loadRuns()
    apiIds.value = []
    secondaryCredentialId.value = null
    forbiddenCredentialId.value = null
    bolaObjectId.value = ''
    bolaExpectDenied.value = false
    bflaExpectDenied.value = false
    requiredRole.value = ''
    approved.value = false
    allowHttp.value = false
    engine.value = 'custom'
    mode.value = 'safe_active'
    showCredentialForm.value = false
    toast.add({ severity: 'success', summary: 'Assessment created', detail: `Run #${run.id} is ready.`, life: 4000 })
  } catch (error) {
    toast.add({ severity: 'error', summary: 'Create failed', detail: getErrorMessage(error), life: 6000 })
  } finally {
    loading.value = false
  }
}

async function startRun(run) {
  try {
    await startAssessmentRun(run.id)
    await loadRuns()
    startPollingForRun(run.id)
  } catch (error) {
    toast.add({ severity: 'error', summary: 'Start failed', detail: getErrorMessage(error), life: 6000 })
  }
}

async function cancelRun(run) {
  try {
    await cancelAssessmentRun(run.id)
    if (activePollRunId.value === run.id) stopPolling()
    await loadRuns()
  } catch (error) {
    toast.add({ severity: 'error', summary: 'Cancel failed', detail: getErrorMessage(error), life: 6000 })
  }
}

async function retryRun(run) {
  try {
    await retryAssessmentRun(run.id)
    await loadRuns()
    startPollingForRun(run.id)
  } catch (error) {
    toast.add({ severity: 'error', summary: 'Retry failed', detail: getErrorMessage(error), life: 6000 })
  }
}

async function exportReport(run, format = 'json') {
  try {
    const report = await generateProjectReport(run.project_id, {
      assessment_run_id: run.id,
      format,
    })
    const response = await downloadProjectReport(report.id)
    const contentType = response.headers?.['content-type'] || (report.format === 'csv' ? 'text/csv' : 'application/json')
    const blob = new Blob([response.data], { type: contentType })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `project-${run.project_id}-report-${report.id}.${report.format || format}`
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  } catch (error) {
    toast.add({ severity: 'error', summary: 'Report failed', detail: getErrorMessage(error), life: 6000 })
  }
}

onMounted(async () => {
  await Promise.all([loadProjects(), loadRuns()])
  const running = runs.value.find((r) => r.status === 'running')
  if (running) startPollingForRun(running.id)
})

useAutoRefresh(() => {
  if (!isPolling.value) loadRuns({ silent: true })
})

onBeforeUnmount(() => {
  stopPolling()
})
</script>

<template>
  <div class="space-y-6">
    <Card>
      <template #title>Create assessment</template>
      <template #content>
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-5">
          <div>
            <label class="field-label">Project</label>
            <Dropdown v-model="projectId" :options="projects" option-label="name" option-value="id" class="w-full" placeholder="Select project" @change="projectChanged" />
          </div>
          <div>
            <label class="field-label">Environment</label>
            <Dropdown v-model="environmentId" :options="environments" option-label="name" option-value="id" class="w-full" placeholder="Select environment" :disabled="!projectId" />
          </div>
          <div>
            <label class="field-label">APIs</label>
            <MultiSelect v-model="apiIds" :options="apis" option-label="name" option-value="id" class="w-full" placeholder="Select APIs" :disabled="!projectId" />
          </div>
          <div>
            <label class="field-label">Engine</label>
            <Dropdown v-model="engine" :options="engineOptions" option-label="label" option-value="value" class="w-full" />
          </div>
          <div>
            <label class="field-label">Assessment mode</label>
            <Dropdown v-model="mode" :options="modeOptions" option-label="label" option-value="value" class="w-full" />
          </div>
        </div>

        <div class="mt-3 rounded-lg border border-sky-200 bg-sky-50/50 p-3 text-xs text-slate-600 dark:border-sky-900 dark:bg-sky-950/20 dark:text-slate-300">
          <p class="font-medium text-slate-700 dark:text-slate-200">{{ mode === 'passive' ? 'Passive mode' : 'Safe active mode' }}</p>
          <p class="mt-1">{{ modeHelp }}</p>
          <p class="mt-2">
            This platform is <strong>out-of-band</strong>: it does not sit in the request path and cannot block live traffic.
            Discovery is <strong>gateway-driven</strong> (APISIX / AWS management APIs) and does not crawl traffic or repositories.
            Blocked, inconclusive and not-tested checks are reported as such and are never counted as passed.
          </p>
        </div>

        <div class="mt-4 grid gap-4 md:grid-cols-2">
          <div>
            <label class="field-label">Primary credential (owner/authorized)</label>
            <Dropdown v-model="credentialId" :options="credentials" option-label="name" option-value="id" class="w-full" placeholder="No auth (public APIs)" show-clear :disabled="!projectId" />
            <p class="mt-1 text-xs text-slate-500">Used for protected APIs and as the baseline identity for BOLA/BFLA checks.</p>
          </div>
          <div class="flex flex-col justify-start">
            <label class="field-label opacity-0" aria-hidden="true">Action</label>
            <div class="flex items-center gap-2">
              <Button :label="showCredentialForm ? 'Close credential form' : 'Add credential'" icon="pi pi-key" size="small" severity="secondary" outlined :disabled="!projectId" @click="showCredentialForm = !showCredentialForm" />
            </div>
          </div>
        </div>

        <div v-if="showCredentialForm" class="mt-4 rounded-lg border border-slate-200 p-4 dark:border-slate-700">
          <div class="grid gap-4 md:grid-cols-3">
            <div>
              <label class="field-label">Credential name</label>
              <input v-model="credForm.name" class="w-full rounded border border-slate-300 px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-900" placeholder="e.g. HRM API Key" />
            </div>
            <div>
              <label class="field-label">Auth type</label>
              <Dropdown v-model="credForm.auth_type" :options="credTypeOptions" option-label="label" option-value="value" class="w-full" />
            </div>
            <div>
              <label class="field-label">Header name</label>
              <input v-model="credForm.header_name" class="w-full rounded border border-slate-300 px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-900" :disabled="credForm.auth_type === 'bearer'" placeholder="x-api-key" />
            </div>
          </div>
          <div class="mt-3 grid gap-4 md:grid-cols-2">
            <div>
              <label class="field-label">Secret (stored encrypted)</label>
              <input v-model="credForm.secret" type="password" class="w-full rounded border border-slate-300 px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-900" placeholder="Enter token/key value" />
            </div>
            <div class="flex items-end">
              <Button label="Save credential" icon="pi pi-save" size="small" :loading="credSaving" :disabled="!credForm.name || !credForm.secret" @click="saveCredential" />
            </div>
          </div>
          <p class="mt-2 text-xs text-slate-500">Secret is sent to backend once and stored encrypted. It is never shown after save. For Bearer, enter only the token (without "Bearer ").</p>
          <div v-if="credentials.length" class="mt-3 text-xs text-slate-500">
            Saved: 
            <span v-for="c in credentials" :key="c.id" class="mr-2 inline-flex items-center gap-1 rounded bg-slate-100 px-2 py-1 dark:bg-slate-800">
              {{ c.name }} ({{ c.auth_type }}, ••••{{ c.secret_hint || '' }})
              <button class="text-red-500" @click="removeCredential(c.id)">x</button>
            </span>
          </div>
        </div>

        <div v-if="engine !== 'zap' && engine !== 'zap_active'" class="mt-4 rounded-lg border border-amber-200 bg-amber-50/40 p-4 dark:border-amber-900 dark:bg-amber-950/20">
          <div class="mb-2 text-sm font-medium text-slate-800 dark:text-slate-100">Authorization test context (BOLA / BFLA)</div>
          <p class="mb-3 text-xs text-slate-600 dark:text-slate-300">Optional, but required to make BOLA/BFLA applicable. The worker will not guess object ownership or role permissions.</p>
          <div class="grid gap-4 md:grid-cols-2">
            <div>
              <label class="field-label">BOLA: secondary (non-owner) credential</label>
              <Dropdown v-model="secondaryCredentialId" :options="credentials.filter(c => c.id !== credentialId)" option-label="name" option-value="id" class="w-full" placeholder="Select non-owner credential" show-clear :disabled="!projectId" />
            </div>
            <div>
              <label class="field-label">BFLA: forbidden (low-privilege) credential</label>
              <Dropdown v-model="forbiddenCredentialId" :options="credentials.filter(c => c.id !== credentialId)" option-label="name" option-value="id" class="w-full" placeholder="Select forbidden credential" show-clear :disabled="!projectId" />
            </div>
          </div>
          <div class="mt-3 grid gap-4 md:grid-cols-2">
            <div>
              <label class="field-label">BOLA: object ID / marker (for selected endpoint)</label>
              <input v-model="bolaObjectId" class="w-full rounded border border-slate-300 px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-900" placeholder="e.g. 123 or known object id" :disabled="!projectId" />
              <div class="mt-2 flex items-center gap-2">
                <Checkbox v-model="bolaExpectDenied" :binary="true" input-id="bola-denied" />
                <label for="bola-denied" class="text-xs text-slate-600 dark:text-slate-300">Secondary credential should be denied for this object (explicit)</label>
              </div>
            </div>
            <div>
              <label class="field-label">BFLA: required role/context label (optional)</label>
              <input v-model="requiredRole" class="w-full rounded border border-slate-300 px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-900" placeholder="e.g. admin-only endpoint" :disabled="!projectId" />
              <div class="mt-2 flex items-center gap-2">
                <Checkbox v-model="bflaExpectDenied" :binary="true" input-id="bfla-denied" />
                <label for="bfla-denied" class="text-xs text-slate-600 dark:text-slate-300">Forbidden credential should be denied (explicit)</label>
              </div>
            </div>
          </div>
          <p class="mt-3 text-xs text-slate-500">Tip: BOLA needs owner + non-owner credentials + object ID. BFLA needs allowed + forbidden credentials. Current safe worker mode checks read-only methods (GET/HEAD/OPTIONS).</p>
        </div>

        <div class="mt-4 grid gap-4 sm:grid-cols-4">
          <div>
            <label class="field-label">Max requests</label>
            <InputNumber v-model="maxRequests" :min="1" :max="500" class="w-full" />
          </div>
          <div>
            <label class="field-label">Requests / second</label>
            <InputNumber v-model="rateLimit" :min="0.1" :max="100" :step="0.5" mode="decimal" class="w-full" />
          </div>
          <div class="flex items-end gap-3 pb-2">
            <Checkbox v-model="approved" :binary="true" input-id="approved" />
            <label for="approved" class="text-sm">I explicitly authorize testing</label>
          </div>
          <div class="flex items-end gap-3 pb-2">
            <Checkbox v-model="allowHttp" :binary="true" input-id="allow-http" />
            <label for="allow-http" class="text-sm">Allow plain HTTP (local only)</label>
          </div>
        </div>
        <Message v-if="approved" severity="warn" class="mt-4">Only explicitly authorized, in-scope targets will be scanned. ZAP active scans can be intrusive; prefer passive scans unless you have explicit approval.</Message>
      <Message v-if="engine === 'zap_active' || engine === 'all'" severity="error" class="mt-3">Includes ZAP active scan (intrusive test payloads). Use only on explicitly authorized targets where you have permission.</Message>
        <Button label="Create run" icon="pi pi-plus" class="mt-4" :loading="loading" :disabled="!projectId || apiIds.length === 0" @click="createRun" />
      </template>
    </Card>

    <Card>
      <template #title>
        <div class="flex items-center justify-between gap-3">
          <span>Coverage &amp; risk</span>
          <Button v-if="projectId" label="Refresh" size="small" severity="secondary" outlined :loading="coverageLoading" @click="loadCoverage" />
        </div>
      </template>
      <template #content>
        <div v-if="!projectId" class="text-sm text-slate-500">Select a project to see coverage and risk.</div>
        <div v-else-if="!coverage" class="text-sm text-slate-500">No coverage data yet. Run discovery and an assessment first.</div>
        <template v-else>
          <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-lg border border-slate-200 p-3 dark:border-slate-700">
              <p class="text-xs uppercase tracking-wide text-slate-500">APIs assessed</p>
              <p class="mt-1 text-2xl font-semibold">{{ coverage.summary.apis_assessed }} / {{ coverage.summary.apis_total }}</p>
            </div>
            <div class="rounded-lg border border-slate-200 p-3 dark:border-slate-700">
              <p class="text-xs uppercase tracking-wide text-slate-500">Coverage</p>
              <p class="mt-1 text-2xl font-semibold">{{ coverage.summary.coverage_percentage }}%</p>
            </div>
            <div class="rounded-lg border border-slate-200 p-3 dark:border-slate-700">
              <p class="text-xs uppercase tracking-wide text-slate-500">Risk level</p>
              <div class="mt-2">
                <Tag :value="String(coverage.summary.risk_level).toUpperCase()" :severity="coverage.summary.risk_level === 'critical' || coverage.summary.risk_level === 'high' ? 'danger' : coverage.summary.risk_level === 'medium' ? 'warn' : coverage.summary.risk_level === 'unknown' ? 'secondary' : 'success'" />
              </div>
            </div>
            <div class="rounded-lg border border-slate-200 p-3 dark:border-slate-700">
              <p class="text-xs uppercase tracking-wide text-slate-500">Open findings</p>
              <p class="mt-1 text-2xl font-semibold">{{ coverage.summary.open_findings.total }}</p>
              <p class="text-xs text-slate-500">{{ coverage.summary.open_findings.critical }} critical · {{ coverage.summary.open_findings.high }} high</p>
            </div>
          </div>

          <div v-if="topRiskApis.length" class="mt-4">
            <p class="mb-2 text-sm font-medium">Highest-risk APIs</p>
            <div class="space-y-2">
              <div v-for="api in topRiskApis" :key="api.id" class="flex flex-wrap items-center justify-between gap-2 rounded border border-slate-200 px-3 py-2 text-sm dark:border-slate-700">
                <div class="min-w-0">
                  <p class="truncate font-medium">{{ api.name || api.path }}</p>
                  <p class="text-xs text-slate-500">{{ (api.methods || []).join(', ') }} {{ api.path }} · {{ api.tests.completed }}/{{ api.tests.applicable }} completed</p>
                </div>
                <div class="flex items-center gap-2">
                  <Tag :value="`risk ${api.risk_score}`" :severity="api.risk_level === 'critical' || api.risk_level === 'high' ? 'danger' : api.risk_level === 'medium' ? 'warn' : 'secondary'" />
                  <Tag :value="`${api.coverage_percentage}%`" severity="info" />
                </div>
              </div>
            </div>
          </div>

          <p class="mt-3 text-xs text-slate-500">
            Coverage counts only checks that actually ran. Blocked, inconclusive, not-tested and not-applicable results are never treated as passed.
          </p>
        </template>
      </template>
    </Card>

        <Card class="relative overflow-hidden">
      <template #title>
        <div class="flex items-center justify-between gap-3">
          <span>Assessment history</span>
          <span v-if="isPolling" class="text-sm font-normal text-slate-500">Updating automatically…</span>
        </div>
      </template>
      <template #content>
        <div class="relative">
          <div v-if="isPolling" class="absolute inset-0 z-10 flex flex-col items-center justify-center rounded-lg bg-white/75 backdrop-blur-[1px] dark:bg-slate-900/70">
            <ProgressSpinner style="width: 48px; height: 48px" stroke-width="4" />
            <p class="mt-3 text-sm font-medium text-slate-700 dark:text-slate-200">
              Assessment #{{ activePollRunId }} is in progress
              <span v-if="activePollRun?.project?.name"> for {{ activePollRun.project.name }}</span>
            </p>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400 text-center px-4">
              <span v-if="activePollRun?.scope?.engine">{{ String(activePollRun.scope.engine).toUpperCase() }} scan</span>
              <span v-if="activePollRun?.environment?.name"> · {{ activePollRun.environment.name }}</span>
              <span v-if="activePollRun?.items?.length"> · {{ activePollRun.items.length }} API(s): {{ activePollRun.items.map(i => { const a = i.discoveredApi || i.discovered_api; return a?.name || a?.path || i.discovered_api_id }).filter(Boolean).slice(0,3).join(', ') }}<span v-if="activePollRun.items.length > 3">...</span></span>
            </p>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">This will update automatically when the run completes.</p>
            <Button label="Cancel run" size="small" severity="danger" outlined class="mt-4 pointer-events-auto" @click="() => { const r = runs.find(x => x.id === activePollRunId); if (r) cancelRun(r); }" />
          </div>

          <div v-if="runs.length === 0" class="text-sm text-slate-500">No assessments have been created.</div>
          <div v-for="run in runs" :key="run.id" class="flex flex-col gap-3 border-b py-4 last:border-0 sm:flex-row sm:items-center sm:justify-between">
            <div>
              <div class="flex items-center gap-2 flex-wrap">
                <strong>Assessment #{{ run.id }}</strong>
                <Tag :value="run.status" :severity="run.status === 'completed' ? 'success' : run.status === 'cancelled' ? 'danger' : run.status === 'running' ? 'warn' : 'info'" />
                <Tag v-if="run.scope?.engine" :value="String(run.scope.engine).toUpperCase()" severity="secondary" />
                <Tag :value="(run.mode || run.scope?.mode) === 'passive' ? 'PASSIVE' : 'SAFE ACTIVE'" severity="info" />
              </div>
              <p class="mt-1 text-xs text-slate-500">
                <span class="font-medium text-slate-600 dark:text-slate-300">Project:</span> {{ run.project?.name || 'Unknown project' }}
                <span v-if="run.environment?.name"> <span class="mx-1">·</span> <span class="font-medium text-slate-600 dark:text-slate-300">Environment:</span> {{ run.environment.name }}</span>
              </p>
              <p class="mt-1 text-xs text-slate-500">
                <span class="font-medium text-slate-600 dark:text-slate-300">APIs{{ run.items?.length ? ` (${run.items.length})` : '' }}:</span>
                <span v-if="run.items?.length">
                  {{ run.items.slice(0, 3).map(i => {
                    const api = i.discoveredApi || i.discovered_api
                    if (!api) return `API #${i.discovered_api_id}`
                    const methods = Array.isArray(api.methods) && api.methods.length ? api.methods.join(',') : ''
                    const endpoint = [methods, api.path].filter(Boolean).join(' ')
                    if (api.name && endpoint) return `${api.name} (${endpoint})`
                    return api.name || endpoint || `API #${i.discovered_api_id}`
                  }).join(' · ') }}
                  <span v-if="run.items.length > 3"> · +{{ run.items.length - 3 }} more</span>
                </span>
                <span v-else>None selected</span>
              </p>
              <p class="mt-1 text-xs text-slate-500"><span class="font-medium text-slate-600 dark:text-slate-300">Created:</span> {{ run.created_at || 'Recently created' }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
              <Button v-if="run.status === 'pending'" label="Start" size="small" @click="startRun(run)" />
              <Button v-if="run.status === 'running'" label="Cancel" size="small" severity="danger" outlined @click="cancelRun(run)" />
              <Button v-if="['failed', 'cancelled', 'completed'].includes(run.status)" label="Retry" size="small" severity="secondary" outlined @click="retryRun(run)" />
              <Button label="JSON report" size="small" severity="secondary" outlined @click="exportReport(run, 'json')" />
            <Button label="CSV report" size="small" severity="secondary" outlined @click="exportReport(run, 'csv')" />
            </div>
          </div>
        </div>
      </template>
    </Card>
  </div>
</template>
