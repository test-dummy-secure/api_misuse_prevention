<script setup>
import { onMounted, reactive, ref } from 'vue'
import Button from 'primevue/button'
import Checkbox from 'primevue/checkbox'
import Column from 'primevue/column'
import DataTable from 'primevue/datatable'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Message from 'primevue/message'
import ProgressSpinner from 'primevue/progressspinner'
import Tag from 'primevue/tag'
import Textarea from 'primevue/textarea'
import { useConfirm } from 'primevue/useconfirm'
import { useToast } from 'primevue/usetoast'
import {
  createEnvironment,
  createProject,
  deleteEnvironment,
  deleteProject,
  listEnvironments,
  listProjects,
} from '../services/projects'
import {
  formatDate,
  formatDateTime,
  getErrorMessage,
  statusSeverity,
  titleCase,
} from '../services/helpers'

const toast = useToast()
const confirm = useConfirm()

const projects = ref([])
const loading = ref(true)
const error = ref('')

const createVisible = ref(false)
const creating = ref(false)
const createError = ref('')
const createForm = reactive({
  name: '',
  description: '',
})

const environmentsVisible = ref(false)
const activeProject = ref(null)
const environments = ref([])
const environmentsLoading = ref(false)
const environmentsError = ref('')
const environmentSaving = ref(false)
const environmentFormError = ref('')
const environmentForm = reactive({
  name: '',
  base_url: '',
  allow_active_testing: false,
})

function environmentCount(project) {
  if (Number.isFinite(Number(project.environments_count))) {
    return Number(project.environments_count)
  }
  if (Array.isArray(project.environments)) {
    return project.environments.length
  }
  return '—'
}

async function loadProjects() {
  loading.value = true
  error.value = ''
  try {
    projects.value = await listProjects()
  } catch (requestError) {
    error.value = getErrorMessage(requestError, 'Unable to load projects.')
    toast.add({
      severity: 'error',
      summary: 'Projects unavailable',
      detail: error.value,
      life: 6000,
    })
  } finally {
    loading.value = false
  }
}

function openCreateDialog() {
  createForm.name = ''
  createForm.description = ''
  createError.value = ''
  createVisible.value = true
}

async function submitProject() {
  createError.value = ''
  if (!createForm.name.trim()) {
    createError.value = 'Project name is required.'
    return
  }

  creating.value = true
  try {
    await createProject({
      name: createForm.name.trim(),
      description: createForm.description.trim() || null,
    })
    createVisible.value = false
    toast.add({
      severity: 'success',
      summary: 'Project created',
      detail: createForm.name.trim(),
      life: 3000,
    })
    await loadProjects()
  } catch (requestError) {
    createError.value = getErrorMessage(requestError, 'Project could not be created.')
    toast.add({
      severity: 'error',
      summary: 'Create project failed',
      detail: createError.value,
      life: 6000,
    })
  } finally {
    creating.value = false
  }
}

function confirmProjectDelete(project) {
  confirm.require({
    header: 'Delete project',
    message: `Delete "${project.name}"? Projects with linked environments or discovery history may be rejected by the backend.`,
    icon: 'pi pi-exclamation-triangle',
    rejectProps: { label: 'Cancel', severity: 'secondary', outlined: true },
    acceptProps: { label: 'Delete project', severity: 'danger' },
    accept: async () => {
      try {
        await deleteProject(project.id)
        toast.add({
          severity: 'success',
          summary: 'Project deleted',
          detail: project.name,
          life: 3000,
        })
        if (activeProject.value?.id === project.id) {
          environmentsVisible.value = false
          activeProject.value = null
        }
        await loadProjects()
      } catch (requestError) {
        toast.add({
          severity: 'error',
          summary: 'Delete failed',
          detail: getErrorMessage(requestError, 'Project could not be deleted.'),
          life: 7000,
        })
      }
    },
  })
}

async function openEnvironments(project) {
  activeProject.value = project
  environmentsVisible.value = true
  environments.value = []
  environmentsError.value = ''
  environmentFormError.value = ''
  environmentForm.name = ''
  environmentForm.base_url = ''
  environmentForm.allow_active_testing = false
  await loadEnvironments()
}

async function loadEnvironments() {
  if (!activeProject.value) return
  environmentsLoading.value = true
  environmentsError.value = ''
  try {
    environments.value = await listEnvironments(activeProject.value.id)
  } catch (requestError) {
    environmentsError.value = getErrorMessage(requestError, 'Unable to load environments.')
    toast.add({
      severity: 'error',
      summary: 'Environments unavailable',
      detail: environmentsError.value,
      life: 6000,
    })
  } finally {
    environmentsLoading.value = false
  }
}

async function submitEnvironment() {
  environmentFormError.value = ''
  if (!activeProject.value) return

  if (!environmentForm.name.trim()) {
    environmentFormError.value = 'Environment name is required.'
    return
  }

  environmentSaving.value = true
  try {
    await createEnvironment(activeProject.value.id, {
      name: environmentForm.name.trim(),
      base_url: environmentForm.base_url.trim() || null,
      allow_active_testing: Boolean(environmentForm.allow_active_testing),
    })
    environmentForm.name = ''
    environmentForm.base_url = ''
    environmentForm.allow_active_testing = false
    toast.add({
      severity: 'success',
      summary: 'Environment created',
      detail: 'The environment is now available for gateway connections.',
      life: 3000,
    })
    await loadEnvironments()
  } catch (requestError) {
    environmentFormError.value = getErrorMessage(
      requestError,
      'Environment could not be created.',
    )
    toast.add({
      severity: 'error',
      summary: 'Create environment failed',
      detail: environmentFormError.value,
      life: 6000,
    })
  } finally {
    environmentSaving.value = false
  }
}

function confirmEnvironmentDelete(environment) {
  confirm.require({
    header: 'Delete environment',
    message: `Delete "${environment.name}"? Linked gateway connections may prevent deletion.`,
    icon: 'pi pi-exclamation-triangle',
    rejectProps: { label: 'Cancel', severity: 'secondary', outlined: true },
    acceptProps: { label: 'Delete environment', severity: 'danger' },
    accept: async () => {
      try {
        await deleteEnvironment(environment.id)
        toast.add({
          severity: 'success',
          summary: 'Environment deleted',
          detail: environment.name,
          life: 3000,
        })
        await loadEnvironments()
      } catch (requestError) {
        toast.add({
          severity: 'error',
          summary: 'Delete failed',
          detail: getErrorMessage(requestError, 'Environment could not be deleted.'),
          life: 7000,
        })
      }
    },
  })
}

onMounted(loadProjects)
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
      <div>
        <h2 class="page-heading">Projects</h2>
        <p class="page-subheading">
          Organize assessment scope and deployment environments.
        </p>
      </div>
      <div class="flex gap-2">
        <Button
          label="Refresh"
          icon="pi pi-refresh"
          severity="secondary"
          outlined
          :loading="loading"
          @click="loadProjects"
        />
        <Button label="New project" icon="pi pi-plus" @click="openCreateDialog" />
      </div>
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
          @click="loadProjects"
        />
      </div>
    </Message>

    <section class="surface-card overflow-hidden">
      <DataTable
        :value="projects"
        data-key="id"
        size="small"
        striped-rows
        :loading="loading"
      >
        <Column header="Project">
          <template #body="{ data }">
            <div class="min-w-0">
              <p class="font-medium text-slate-900 dark:text-white">{{ data.name }}</p>
              <p
                v-if="data.description"
                class="mt-0.5 line-clamp-2 max-w-xl text-xs text-slate-500 dark:text-slate-400"
              >
                {{ data.description }}
              </p>
              <p v-else class="mt-0.5 text-xs text-slate-400 dark:text-slate-500">
                No description
              </p>
            </div>
          </template>
        </Column>
        <Column header="Environments" style="width: 10rem">
          <template #body="{ data }">
            <span class="text-sm text-slate-700 dark:text-slate-300">
              {{ environmentCount(data) }}
            </span>
          </template>
        </Column>
        <Column header="Created" style="width: 11rem">
          <template #body="{ data }">
            <span class="text-sm text-slate-600 dark:text-slate-300">
              {{ formatDate(data.created_at) }}
            </span>
          </template>
        </Column>
        <Column header="Actions" style="width: 18rem">
          <template #body="{ data }">
            <div class="table-actions">
              <Button
                label="Environments"
                icon="pi pi-sitemap"
                size="small"
                severity="secondary"
                outlined
                @click="openEnvironments(data)"
              />
              <Button
                icon="pi pi-trash"
                size="small"
                severity="danger"
                text
                aria-label="Delete project"
                @click="confirmProjectDelete(data)"
              />
            </div>
          </template>
        </Column>

        <template #empty>
          <div class="empty-state">
            <div class="empty-state-icon">
              <i class="pi pi-folder-open"></i>
            </div>
            <p class="text-sm font-medium text-slate-700 dark:text-slate-200">
              No projects yet
            </p>
            <p class="mt-1 max-w-md text-sm text-slate-500 dark:text-slate-400">
              Create a project to group environments, gateway connections and discovered APIs.
            </p>
            <Button
              label="Create your first project"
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
      header="New project"
      :style="{ width: '32rem' }"
      :breakpoints="{ '640px': '95vw' }"
      :draggable="false"
    >
      <Message v-if="createError" severity="error" :closable="false" class="mb-4">
        {{ createError }}
      </Message>
      <form class="space-y-4" @submit.prevent="submitProject">
        <div>
          <label for="project-name" class="field-label">Name</label>
          <InputText
            id="project-name"
            v-model="createForm.name"
            class="w-full"
            placeholder="e.g. Payments platform"
            autofocus
            :disabled="creating"
          />
        </div>
        <div>
          <label for="project-description" class="field-label">Description</label>
          <Textarea
            id="project-description"
            v-model="createForm.description"
            class="w-full"
            rows="3"
            auto-resize
            placeholder="Scope, owner or assessment notes"
            :disabled="creating"
          />
          <p class="field-hint">Optional. Stored with the project.</p>
        </div>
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
            label="Create project"
            icon="pi pi-plus"
            :loading="creating"
            :disabled="creating"
            @click="submitProject"
          />
        </div>
      </template>
    </Dialog>

    <Dialog
      v-model:visible="environmentsVisible"
      modal
      :header="activeProject ? `Environments · ${activeProject.name}` : 'Environments'"
      :style="{ width: '46rem' }"
      :breakpoints="{ '768px': '95vw' }"
      :draggable="false"
    >
      <div class="space-y-5">
        <Message v-if="environmentsError" severity="error" :closable="false">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <span>{{ environmentsError }}</span>
            <Button
              label="Retry"
              icon="pi pi-refresh"
              size="small"
              severity="danger"
              text
              @click="loadEnvironments"
            />
          </div>
        </Message>

        <div v-if="environmentsLoading" class="flex items-center justify-center py-10">
          <ProgressSpinner style="width: 34px; height: 34px" stroke-width="4" />
        </div>

        <div v-else-if="environments.length" class="space-y-2">
          <article
            v-for="environment in environments"
            :key="environment.id"
            class="surface-muted flex flex-col gap-3 p-3 sm:flex-row sm:items-center sm:justify-between"
          >
            <div class="min-w-0">
              <div class="flex flex-wrap items-center gap-2">
                <p class="font-medium text-slate-900 dark:text-white">{{ environment.name }}</p>
                <Tag
                  v-if="environment.approval_status"
                  :value="titleCase(environment.approval_status)"
                  :severity="statusSeverity(environment.approval_status)"
                />
                <Tag
                  v-if="typeof environment.allow_active_testing === 'boolean'"
                  :value="
                    environment.allow_active_testing
                      ? 'Active testing allowed'
                      : 'Active testing not allowed'
                  "
                  :severity="environment.allow_active_testing ? 'warn' : 'secondary'"
                />
                <Tag
                  v-else
                  value="Active testing not specified"
                  severity="secondary"
                />
              </div>
              <p class="mt-1 break-all text-xs text-slate-500 dark:text-slate-400">
                {{ environment.base_url || 'No base URL configured' }}
              </p>
              <p class="mt-0.5 text-[11px] text-slate-400 dark:text-slate-500">
                Created {{ formatDateTime(environment.created_at) }}
              </p>
            </div>
            <Button
              icon="pi pi-trash"
              size="small"
              severity="danger"
              text
              aria-label="Delete environment"
              @click="confirmEnvironmentDelete(environment)"
            />
          </article>
        </div>

        <div v-else class="empty-state !py-8">
          <div class="empty-state-icon">
            <i class="pi pi-sitemap"></i>
          </div>
          <p class="text-sm font-medium text-slate-700 dark:text-slate-200">
            No environments yet
          </p>
          <p class="mt-1 max-w-md text-sm text-slate-500 dark:text-slate-400">
            Add an environment so gateway connections and API discovery can be scoped correctly.
          </p>
        </div>

        <div class="border-t border-slate-200 pt-5 dark:border-slate-800">
          <h4 class="text-sm font-semibold text-slate-900 dark:text-white">Add environment</h4>
          <Message
            v-if="environmentFormError"
            severity="error"
            :closable="false"
            class="mt-3"
          >
            {{ environmentFormError }}
          </Message>
          <form class="mt-3 space-y-4" @submit.prevent="submitEnvironment">
            <div class="grid gap-4 sm:grid-cols-2">
              <div>
                <label for="environment-name" class="field-label">Name</label>
                <InputText
                  id="environment-name"
                  v-model="environmentForm.name"
                  class="w-full"
                  placeholder="e.g. Staging"
                  :disabled="environmentSaving"
                />
              </div>
              <div>
                <label for="environment-url" class="field-label">Base URL</label>
                <InputText
                  id="environment-url"
                  v-model="environmentForm.base_url"
                  class="w-full"
                  placeholder="https://api.staging.example.com"
                  :disabled="environmentSaving"
                />
              </div>
            </div>
            <div class="flex items-center gap-2">
              <Checkbox
                v-model="environmentForm.allow_active_testing"
                input-id="allow-active-testing"
                binary
                :disabled="environmentSaving"
              />
              <label
                for="allow-active-testing"
                class="text-sm text-slate-700 dark:text-slate-300"
              >
                Allow active security testing in this environment
              </label>
            </div>
            <div class="flex justify-end">
              <Button
                type="submit"
                label="Add environment"
                icon="pi pi-plus"
                size="small"
                :loading="environmentSaving"
                :disabled="environmentSaving"
              />
            </div>
          </form>
        </div>
      </div>
    </Dialog>
  </div>
</template>
