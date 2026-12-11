import { createRouter, createWebHistory } from 'vue-router'
import { config } from './api'

export const router = createRouter({
  history: createWebHistory(config.base.replace(/\/$/, '') + '/'),
  routes: [
    { path: '/', name: 'today', component: () => import('./views/TodayView.vue'), meta: { title: 'Today' } },
    { path: '/event', name: 'event', component: () => import('./views/EventView.vue'), meta: { title: 'Event day' } },
    { path: '/people', name: 'people', component: () => import('./views/PeopleView.vue'), meta: { title: 'People' } },
    { path: '/people/:id', name: 'person', component: () => import('./views/PersonView.vue'), meta: { title: 'Person' } },
    { path: '/runs', name: 'runs', component: () => import('./views/RunsView.vue'), meta: { title: 'Runs' } },
    { path: '/runs/:id', name: 'run', component: () => import('./views/RunView.vue'), meta: { title: 'Run' } },
    { path: '/recordings/:id', name: 'recording', component: () => import('./views/RecordingView.vue'), meta: { title: 'Recording' } },
    { path: '/handsets/:id', name: 'handset', component: () => import('./views/HandsetView.vue'), meta: { title: 'Handset' } },
    { path: '/:rest(.*)*', name: 'missing', component: () => import('./views/MissingView.vue'), meta: { title: 'Not found' } },
  ],
  scrollBehavior: (_to, _from, saved) => saved ?? { top: 0 },
})

router.afterEach((to) => {
  document.title = `${String(to.meta.title ?? 'Console')} · MonadCount`
})
