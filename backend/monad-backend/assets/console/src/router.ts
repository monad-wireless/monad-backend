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
    { path: '/devices', name: 'devices', component: () => import('./views/DevicesView.vue'), meta: { title: 'Devices' } },
    { path: '/quests', name: 'quests', component: () => import('./views/QuestsView.vue'), meta: { title: 'Quests' } },
    { path: '/quests/:name', name: 'quest', component: () => import('./views/QuestView.vue'), meta: { title: 'Quest' } },
    { path: '/passes', name: 'passes', component: () => import('./views/PassesView.vue'), meta: { title: 'Access passes' } },
    { path: '/notifications', name: 'notifications', component: () => import('./views/NotificationsView.vue'), meta: { title: 'Notifications' } },
    { path: '/notifications/:id', name: 'notification', component: () => import('./views/NotificationView.vue'), meta: { title: 'Notification' } },
    { path: '/lab', name: 'lab', component: () => import('./views/LabView.vue'), meta: { title: 'Lab' } },
    { path: '/lab/placements', redirect: (to) => ({ path: '/lab', query: { ...to.query, tab: 'placements' } }) },
    { path: '/lab/ground-truth/:id', name: 'ground-truth', component: () => import('./views/GroundTruthView.vue'), meta: { title: 'Ground truth' } },
    { path: '/settings', name: 'settings', component: () => import('./views/SettingsView.vue'), meta: { title: 'Settings' } },
    { path: '/:rest(.*)*', name: 'missing', component: () => import('./views/MissingView.vue'), meta: { title: 'Not found' } },
  ],
  scrollBehavior: (_to, _from, saved) => saved ?? { top: 0 },
})

router.afterEach((to) => {
  document.title = `${String(to.meta.title ?? 'Console')} · MonadCount`
})
