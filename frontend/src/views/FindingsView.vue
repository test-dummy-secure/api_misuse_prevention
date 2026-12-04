<script setup>
import { onMounted, ref } from 'vue'
import Card from 'primevue/card'
import Dropdown from 'primevue/dropdown'
import Tag from 'primevue/tag'
import Button from 'primevue/button'
import { useToast } from 'primevue/usetoast'
import { useAutoRefresh } from '../composables/useAutoRefresh'
import { listFindings, updateFindingStatus } from '../services/assessments'
import { getErrorMessage } from '../services/helpers'

const toast = useToast()
const findings = ref([])
const severity = ref(null)
const status = ref(null)
const severities = ['Critical', 'High', 'Medium', 'Low', 'Informational']
const statuses = ['open', 'accepted', 'resolved', 'false_positive']

async function load(options = {}) {
  const silent = options?.silent === true
  try {
    const data = await listFindings({
      severity: severity.value,
      status: status.value,
    })
    findings.value = Array.isArray(data?.data) ? data.data : (Array.isArray(data) ? data : [])
  } catch (error) {
    if (!silent) {
      toast.add({ severity: 'error', summary: 'Load failed', detail: getErrorMessage(error), life: 6000 })
    }
  }
}

async function changeStatus(finding, nextStatus) {
  try {
    await updateFindingStatus(finding.id, nextStatus)
    await load()
  } catch (error) {
    toast.add({ severity: 'error', summary: 'Update failed', detail: getErrorMessage(error), life: 6000 })
  }
}

onMounted(() => load())
useAutoRefresh(() => load({ silent: true }))
</script>

<template>
  <div class="space-y-6">
    <Card>
      <template #title>Security findings</template>
      <template #subtitle>Results derived from completed assessment evidence</template>
      <template #content>
        <div class="mb-5 flex flex-wrap gap-3">
          <Dropdown v-model="severity" :options="severities" placeholder="All severities" show-clear class="w-48" @change="load" />
          <Dropdown v-model="status" :options="statuses" placeholder="All statuses" show-clear class="w-48" @change="load" />
        </div>
        <div v-if="findings.length === 0" class="text-sm text-slate-500">No findings match the current filters.</div>
        <article v-for="finding in findings" :key="finding.id" class="border-b py-4 last:border-0">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div>
              <h3 class="font-semibold text-slate-900 dark:text-slate-100">{{ finding.title }}</h3>
              <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">{{ finding.description || 'No description was recorded.' }}</p>
              <p class="mt-2 text-xs text-slate-500">
                {{ finding.discovered_api?.path || 'Unknown API path' }} · {{ finding.classification }}
              </p>
            </div>
            <div class="flex items-center gap-2">
              <Tag :value="finding.severity" :severity="finding.severity === 'Critical' || finding.severity === 'High' ? 'danger' : 'warning'" />
              <Tag :value="finding.status" severity="secondary" />
            </div>
          </div>
          <div class="mt-3 flex flex-wrap gap-2">
            <Button v-if="finding.status !== 'resolved'" label="Resolve" size="small" outlined @click="changeStatus(finding, 'resolved')" />
            <Button v-if="finding.status !== 'accepted'" label="Accept risk" size="small" severity="secondary" outlined @click="changeStatus(finding, 'accepted')" />
          </div>
        </article>
      </template>
    </Card>
  </div>
</template>
