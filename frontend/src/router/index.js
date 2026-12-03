import { createRouter, createWebHistory } from 'vue-router'
import pinia from '../stores'
import { useAuthStore } from '../stores/auth'
import AppShell from '../components/AppShell.vue'

const routes = [
  {
    path: '/login',
    name: 'login',
    component: () => import('../views/LoginView.vue'),
    meta: { guestOnly: true, title: 'Sign in' },
  },
  {
    path: '/register',
    name: 'register',
    component: () => import('../views/RegisterView.vue'),
    meta: { guestOnly: true, title: 'Create account' },
  },
  {
    path: '/',
    component: AppShell,
    meta: { requiresAuth: true },
    children: [
      { path: '', redirect: { name: 'dashboard' } },
      {
        path: 'dashboard',
        name: 'dashboard',
        component: () => import('../views/DashboardView.vue'),
        meta: { requiresAuth: true, title: 'Dashboard' },
      },
      {
        path: 'projects',
        name: 'projects',
        component: () => import('../views/ProjectsView.vue'),
        meta: { requiresAuth: true, title: 'Projects' },
      },
      {
        path: 'gateway-connections',
        name: 'gateway-connections',
        component: () => import('../views/GatewayConnectionsView.vue'),
        meta: { requiresAuth: true, title: 'Gateway Connections' },
      },
      {
        path: 'discovered-apis',
        name: 'discovered-apis',
        component: () => import('../views/DiscoveredApisView.vue'),
        meta: { requiresAuth: true, title: 'Discovered APIs' },
      },
      {
        path: 'assessments',
        name: 'assessments',
        component: () => import('../views/AssessmentsView.vue'),
        meta: { requiresAuth: true, title: 'Assessments' },
      },
      {
        path: 'findings',
        name: 'findings',
        component: () => import('../views/FindingsView.vue'),
        meta: { requiresAuth: true, title: 'Findings' },
      },
    ],
  },
  {
    path: '/:pathMatch(.*)*',
    redirect: { name: 'dashboard' },
  },
]

const router = createRouter({
  history: createWebHistory(),
  routes,
  scrollBehavior() {
    return { top: 0 }
  },
})

router.beforeEach(async (to) => {
  const auth = useAuthStore(pinia)
  await auth.initialize()

  if (to.meta.requiresAuth && !auth.isAuthenticated) {
    return {
      name: 'login',
      query: to.fullPath && to.fullPath !== '/' ? { redirect: to.fullPath } : {},
    }
  }

  if (to.meta.guestOnly && auth.isAuthenticated) {
    return { name: 'dashboard' }
  }

  return true
})

router.afterEach((to) => {
  const base = 'API Security Assessment'
  document.title = to.meta.title ? `${to.meta.title} · ${base}` : base
})

export default router
