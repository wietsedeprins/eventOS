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
      { path: 'customers', name: 'customers', component: () => import('./pages/customers/CustomerListPage.vue'), meta: { title: 'Klanten' } },
      { path: 'customers/:id', name: 'customer', component: () => import('./pages/customers/CustomerDetailPage.vue'), props: true, meta: { title: 'Klant' } },
      { path: 'finance', name: 'finance', component: () => import('./pages/billing/FinancePage.vue'), meta: { title: 'Financiën' } },
      { path: 'invoices', name: 'invoices', component: () => import('./pages/billing/InvoicesPage.vue'), meta: { title: 'Facturatievoorbereiding' } },
      { path: 'branded-apps', name: 'branded-apps', component: () => import('./pages/whitelabel/BrandedAppsPage.vue'), meta: { title: 'Branded apps' } },
      { path: 'branded-apps/:id', name: 'branded-app', component: () => import('./pages/whitelabel/BrandedAppDetailPage.vue'), props: true, meta: { title: 'Branded app' } },
      { path: 'domains', name: 'domains', component: () => import('./pages/whitelabel/DomainsPage.vue'), meta: { title: 'Domeinnamen' } },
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
