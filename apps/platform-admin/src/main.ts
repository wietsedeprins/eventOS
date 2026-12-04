import { createApp } from 'vue'
import { applyBrand } from '@eventos/web-core'
import App from './App.vue'
import { router } from './router'
import './style.css'

/** The admin console has its own fixed colors so it is never mistaken for an organizer's portal. */
const ADMIN_BRAND = { primary: '#0F172A', accent: '#6366F1' }

applyBrand(ADMIN_BRAND)
createApp(App).use(router).mount('#app')
