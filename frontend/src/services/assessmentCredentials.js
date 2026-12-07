import api from './api'
import { unwrap, unwrapList } from './helpers'

export async function listAssessmentCredentials(projectId) {
  const { data } = await api.get('/assessment-credentials', { params: { project_id: projectId } })
  return unwrapList(data)
}

export async function createAssessmentCredential(payload) {
  const { data } = await api.post('/assessment-credentials', payload)
  return unwrap(data)
}

export async function deleteAssessmentCredential(id) {
  const { data } = await api.delete(`/assessment-credentials/${id}`)
  return data
}
