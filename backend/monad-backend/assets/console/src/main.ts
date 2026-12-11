import { createApp } from 'vue'
import App from './App.vue'
import { router } from './router'
import { loadSession } from './api'
import './styles.css'

// The session (user, CSRF token, classic links) first: every write needs the token, and the
// shell's menu needs the links.
// Mount after the router has resolved the first (lazy) view: otherwise that view arrives as an
// enter transition and starts at opacity 0 until the next animation frame.
loadSession()
  .catch(() => null)
  .finally(async () => {
    const app = createApp(App).use(router)
    await router.isReady()
    app.mount('#console')
  })
