import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { Permission } from '@eventos/web-core'
import { session } from './api'
import { can, loadEntitlements, loadOrganizations, selectOrganization } from './organizations'

declare module 'vue-router' {
  interface RouteMeta {
    /** Reachable without signing in. */
    public?: boolean
    /** Only for visitors who are not signed in (login, register). */
    guestOnly?: boolean
    /** UI-level permission check; the API enforces it again. */
    permission?: string
    title?: string
  }
}

const routes: RouteRecordRaw[] = [
  { path: '/login', name: 'login', component: () => import('./pages/auth/LoginPage.vue'), meta: { public: true, guestOnly: true, title: 'Aanmelden' } },
  { path: '/register', name: 'register', component: () => import('./pages/auth/RegisterPage.vue'), meta: { public: true, guestOnly: true, title: 'Account aanmaken' } },
  { path: '/forgot-password', name: 'forgot-password', component: () => import('./pages/auth/ForgotPasswordPage.vue'), meta: { public: true, title: 'Wachtwoord vergeten' } },
  { path: '/reset-password', name: 'reset-password', component: () => import('./pages/auth/ResetPasswordPage.vue'), meta: { public: true, title: 'Nieuw wachtwoord' } },
  { path: '/invitations/accept', name: 'invitation', component: () => import('./pages/auth/InvitationPage.vue'), meta: { public: true, title: 'Uitnodiging' } },

  { path: '/', name: 'home', component: () => import('./pages/HomeRedirect.vue') },
  { path: '/organizations', name: 'organizations', component: () => import('./pages/OrganizationsPage.vue'), meta: { title: 'Organisaties' } },
  { path: '/profile', name: 'profile', component: () => import('./pages/ProfilePage.vue'), meta: { title: 'Profiel' } },

  {
    path: '/o/:org',
    component: () => import('./layouts/PortalLayout.vue'),
    props: true,
    children: [
      { path: '', name: 'dashboard', component: () => import('./pages/org/DashboardPage.vue'), props: true, meta: { title: 'Dashboard' } },
      { path: 'events', name: 'events', component: () => import('./pages/org/events/EventListPage.vue'), props: true, meta: { title: 'Evenementen' } },
      { path: 'events/new', name: 'event-create', component: () => import('./pages/org/events/EventCreatePage.vue'), props: true, meta: { title: 'Nieuw evenement', permission: Permission.EventsCreate } },
      {
        path: 'events/:event',
        component: () => import('./pages/org/events/EventLayout.vue'),
        props: true,
        children: [
          { path: '', name: 'event', component: () => import('./pages/org/events/EventOverviewPage.vue'), props: true, meta: { title: 'Evenement' } },
          { path: 'edit', name: 'event-edit', component: () => import('./pages/org/events/EventEditPage.vue'), props: true, meta: { title: 'Evenement bewerken' } },
          { path: 'team', name: 'event-team', component: () => import('./pages/org/events/EventTeamPage.vue'), props: true, meta: { title: 'Team' } },
          { path: 'program', name: 'event-program', component: () => import('./pages/org/events/experience/EventProgramPage.vue'), props: true, meta: { title: 'Programma' } },
          { path: 'info', name: 'event-info', component: () => import('./pages/org/events/experience/EventInfoPage.vue'), props: true, meta: { title: 'Info & FAQ' } },
          { path: 'news', name: 'event-news', component: () => import('./pages/org/events/experience/EventNewsPage.vue'), props: true, meta: { title: 'Nieuws & push' } },
          { path: 'app', name: 'event-app', component: () => import('./pages/org/events/experience/EventAppSettingsPage.vue'), props: true, meta: { title: 'App-instellingen' } },
        ],
      },
      { path: 'team', name: 'members', component: () => import('./pages/org/members/MembersPage.vue'), props: true, meta: { title: 'Medewerkers', permission: Permission.MembersView } },
      { path: 'team/invitations', name: 'invitations', component: () => import('./pages/org/members/InvitationsPage.vue'), props: true, meta: { title: 'Uitnodigingen', permission: Permission.MembersInvite } },
      { path: 'team/roles', name: 'roles', component: () => import('./pages/org/members/RolesPage.vue'), props: true, meta: { title: 'Rollen', permission: Permission.RolesView } },
      { path: 'subscription', name: 'subscription', component: () => import('./pages/org/SubscriptionPage.vue'), props: true, meta: { title: 'Abonnement', permission: Permission.SubscriptionView } },
      { path: 'domains', name: 'domains', component: () => import('./pages/org/DomainsPage.vue'), props: true, meta: { title: 'Domeinnamen' } },
      { path: 'apps', name: 'apps', component: () => import('./pages/org/apps/AppsPage.vue'), props: true, meta: { title: 'Eigen app' } },
      { path: 'apps/:app', name: 'app', component: () => import('./pages/org/apps/AppDetailPage.vue'), props: true, meta: { title: 'Eigen app' } },
      { path: 'branding', name: 'branding', component: () => import('./pages/org/BrandingPage.vue'), props: true, meta: { title: 'Branding' } },
      { path: 'settings', name: 'settings', component: () => import('./pages/org/SettingsPage.vue'), props: true, meta: { title: 'Instellingen' } },
      { path: 'activity', name: 'activity', component: () => import('./pages/org/ActivityPage.vue'), props: true, meta: { title: 'Activiteit', permission: Permission.AuditView } },
      { path: 'forbidden', name: 'forbidden', component: () => import('./pages/ForbiddenPage.vue'), props: true, meta: { title: 'Geen toegang' } },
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

  if (to.meta.guestOnly && user) return { name: 'home' }
  if (!to.meta.public && !user) return { name: 'login', query: to.fullPath !== '/' ? { redirect: to.fullPath } : {} }

  const orgId = typeof to.params.org === 'string' ? to.params.org : null
  if (user && orgId) {
    await loadOrganizations().catch(() => [])
    // Not a member (or not existing): the same 404 the API would give.
    if (!selectOrganization(orgId)) return { name: 'not-found', params: { pathMatch: to.path.slice(1).split('/') } }
    await loadEntitlements(orgId)
    if (to.meta.permission && !can(to.meta.permission)) return { name: 'forbidden', params: { org: orgId } }
  } else if (!orgId) {
    selectOrganization(null)
  }

  return true
})

router.afterEach((to) => {
  const title = to.meta.title
  document.title = title ? `${title} · EventOS` : 'EventOS'
})
