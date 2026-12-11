// One shared clock for every relative time on screen, ticking every 5 s.
import { ref } from 'vue'

export const now = ref(Date.now())
window.setInterval(() => { now.value = Date.now() }, 5_000)
