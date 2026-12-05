import { createApp } from 'vue'
import App from './App.vue'
import { router } from './router'
import { applyBrand } from '@eventos/web-core'
import { loadHostBrand, loadPlatform } from './platform'
import './style.css'

void loadPlatform()
void loadHostBrand().then((brand) => {
  if (!brand) return
  applyBrand({ primary: brand.branding.primary_color, accent: brand.branding.accent_color })
  document.title = `${brand.branding.display_name ?? brand.organization.name} – Portaal`
})
createApp(App).use(router).mount('#app')
