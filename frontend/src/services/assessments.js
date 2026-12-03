import api from './api'

export async function listAssessmentRuns(params = {}) {
  const { data } = await api.get('/assessment-runs', { params })
  return data
}

export async function createAssessmentRun(payload) {
  const { data } = await api.post('/assessment-runs', payload)
  return data
}

export async function getAssessmentRun(id) {
  const { data } = await api.get(`/assessment-runs/${id}`)
  return data
}

export async function startAssessmentRun(id) {
  const { data } = await api.post(`/assessment-runs/${id}/start`)
  return data
}

export async function cancelAssessmentRun(id) {
  const { data } = await api.post(`/assessment-runs/${id}/cancel`)
  return data
}

export async function retryAssessmentRun(id) {
  const { data } = await api.post(`/assessment-runs/${id}/retry`)
  return data
}

export async function listFindings(params = {}) {
  const { data } = await api.get('/findings', { params })
  return data
}

export async function updateFindingStatus(id, status) {
  const { data } = await api.patch(`/findings/${id}/status`, { status })
  return data
}

export async function generateProjectReport(projectId, payload) {
  const { data } = await api.post(`/projects/${projectId}/reports`, payload)
  return data
}

export async function downloadProjectReport(reportId) {
  const response = await api.get(`/reports/${reportId}/download`, {
    responseType: 'blob',
  })
  return response
}
