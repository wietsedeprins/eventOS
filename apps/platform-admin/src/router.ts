import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { session } from './api'
import { isPlatformAdmin } from './access'

declare module 'vue-router' {
  interface RouteMeta {
    /** Reachable without signing in. */
    public?: boolean
    /** Only for visitors who are not signed in. */
    guestOnly?: boolean
    title?: string
  }
}

const routes: RouteRecordRaw[] = [
  { path: '/login', name: 'login', component: () => import('./pages/auth/LoginPage.vue'), meta: { public: true, guestOnly: true, title: 'Aanmelden' } },
  { path: '/no-access', name: 'no-access', component: () => import('./pages/NoAccessPage.vue'), meta: { public: true, title: 'Geen toegang' } },
  {
    path: '/',
    component: () => import('./layouts/AdminLayout.vue'),
    children: [
      { path: '', name: 'dashboard', component: () => import('./pages/DashboardPage.vue'), meta: { title: 'Dashboard' } },
      { path: 'organizations', name: 'organizations', component: () => import('./pages/organizations/OrganizationListPage.vue'), meta: { title: 'Organisaties' } },
      { path: 'organizations/:id', name: 'organization', component: () => import('./pages/organizations/OrganizationDetailPage.vue'), props: true, meta: { title: 'Organisatie' } },
      { path: 'users', name: 'users', component: () => import('./pages/users/UserListPage.vue'), meta: { title: 'Gebruikers' } },
      { path: 'users/:id', name: 'user', component: () => import('./pages/users/UserDetailPage.vue'), props: true, meta: { title: 'Gebruiker' } },
      { path: 'subscriptions', name: 'subscriptions', component: () => import('./pages/SubscriptionsPage.vue'), meta: { title: 'Abonnementen' } },
      { path: 'plans', name: 'plans', component: () => import('./pages/PlansPage.vue'), meta: { title: 'Plannen' } },
      { path: 'events', name: 'events', component: () => import('./pages/EventsPage.vue'), meta: { title: 'Evenementen' } },
      { path: 'audit-logs', name: 'audit-logs', component: () => import('./pages/AuditLogPage.vue'), meta: { title: 'Auditlog' } },
      { path: 'settings', name: 'settings', component: () => import('./pages/SettingsPage.vue'), meta: { title: 'Platforminstellingen' } },
    ],
  },
  { path: '/:pathMatch(.*)*', name: 'not-found', component: () => import('./pages/NotFoundPage.vue'), meta: { public: true, title: 'Niet gevonden' } },
]

export const router = createRouter({
  history: createWebHistory(),
  routes,
  scrollBehavior: (_to, _from, saved) => saved ?? { top: 0 },
})

router.beforeEach(async (to) => {
  const user = await session.load().catch(() => null)

  if (to.meta.guestOnly && user) return isPlatformAdmin(user) ? { name: 'dashboard' } : { name: 'no-access' }
  if (to.meta.public) return true
  if (!user) return { name: 'login', query: to.fullPath !== '/' ? { redirect: to.fullPath } : {} }
  if (!isPlatformAdmin(user)) return { name: 'no-access' }
  return true
})

router.afterEach((to) => {
  document.title = to.meta.title ? `${to.meta.title} · EventOS Platform Admin` : 'EventOS Platform Admin'
})
