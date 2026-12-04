import { createApp } from 'vue'
import App from './App.vue'
import { router } from './router'
import { loadPlatform } from './platform'
import './style.css'

void loadPlatform()
createApp(App).use(router).mount('#app')
