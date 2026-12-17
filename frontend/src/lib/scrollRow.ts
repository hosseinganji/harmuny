import type { Directive } from 'vue'

/**
 * v-scroll-row: a horizontal row that a mouse can move. The wheel scrolls it sideways (and hands over to the
 * page once the row reaches its end), and it can be dragged like on a phone. Touch and trackpads keep their
 * own sideways scrolling.
 */
interface State {
  target: number
  frame: number
  cleanup: () => void
}
const states = new WeakMap<HTMLElement, State>()

// While the page is being scrolled, a row passing under the pointer must not catch the wheel: it moves
// sideways only once the wheel starts on it.
let lastPageWheel = 0
let watchingPage = false
function watchPage() {
  if (watchingPage) return
  watchingPage = true
  window.addEventListener('wheel', (e) => {
    if (!e.defaultPrevented) lastPageWheel = performance.now()
  }, { passive: true })
}

/** How far the row can scroll, as scrollLeft values (they run negative in right-to-left pages). */
function range(el: HTMLElement): [number, number] {
  const max = Math.max(0, el.scrollWidth - el.clientWidth)
  return getComputedStyle(el).direction === 'rtl' ? [-max, 0] : [0, max]
}
const clamp = (v: number, [lo, hi]: [number, number]) => Math.min(hi, Math.max(lo, v))

/** Snapping fights a scroll that moves a few pixels at a time; it is back on once the row stops. */
function pauseSnap(el: HTMLElement) {
  el.style.scrollSnapType = 'none'
}
function resumeSnap(el: HTMLElement) {
  el.style.scrollSnapType = ''
}

function animate(el: HTMLElement, s: State) {
  cancelAnimationFrame(s.frame)
  const step = () => {
    const diff = s.target - el.scrollLeft
    if (Math.abs(diff) < 1) {
      el.scrollLeft = s.target
      s.frame = 0
      resumeSnap(el)
      return
    }
    el.scrollLeft += diff * 0.22
    s.frame = requestAnimationFrame(step)
  }
  s.frame = requestAnimationFrame(step)
}

export const vScrollRow: Directive<HTMLElement> = {
  mounted(el) {
    const s: State = { target: 0, frame: 0, cleanup: () => {} }
    const rtl = () => getComputedStyle(el).direction === 'rtl'
    watchPage()

    function onWheel(e: WheelEvent) {
      // A trackpad's sideways swipe, or shift + wheel, already scrolls the row.
      if (e.deltaX !== 0 || e.shiftKey || e.ctrlKey || el.scrollWidth <= el.clientWidth) return
      if (performance.now() - lastPageWheel < 350) return
      const lines = e.deltaMode === 1 ? 40 : e.deltaMode === 2 ? el.clientWidth : 1
      // Down moves forward: right in left-to-right pages, left in right-to-left ones.
      const delta = e.deltaY * lines * (rtl() ? -1 : 1)
      const r = range(el)
      const from = s.frame ? s.target : el.scrollLeft
      const to = clamp(from + delta, r)
      // At the end already: let the page scroll instead.
      if (Math.abs(to - from) < 1) return
      e.preventDefault()
      s.target = to
      pauseSnap(el)
      animate(el, s)
    }

    // Dragging with the mouse. A drag that moved is not a click on the card under it.
    let start: { x: number; left: number; id: number } | null = null
    let dragged = false
    function onDown(e: PointerEvent) {
      if (e.pointerType !== 'mouse' || e.button !== 0) return
      cancelAnimationFrame(s.frame)
      s.frame = 0
      start = { x: e.clientX, left: el.scrollLeft, id: e.pointerId }
      dragged = false
    }
    function onMove(e: PointerEvent) {
      if (!start || e.pointerId !== start.id) return
      const dx = e.clientX - start.x
      if (!dragged && Math.abs(dx) < 6) return
      if (!dragged) {
        dragged = true
        pauseSnap(el)
        el.setPointerCapture(e.pointerId)
        el.style.cursor = 'grabbing'
        el.style.userSelect = 'none'
      }
      el.scrollLeft = clamp(start.left - dx, range(el))
    }
    function onUp(e: PointerEvent) {
      if (!start || e.pointerId !== start.id) return
      start = null
      el.style.cursor = ''
      el.style.userSelect = ''
      if (dragged) {
        if (el.hasPointerCapture(e.pointerId)) el.releasePointerCapture(e.pointerId)
        resumeSnap(el)
      }
    }
    function onClick(e: MouseEvent) {
      if (!dragged) return
      dragged = false
      e.preventDefault()
      e.stopPropagation()
    }
    // Links and pictures would otherwise start the browser's own drag.
    const onDragStart = (e: DragEvent) => e.preventDefault()

    el.addEventListener('wheel', onWheel, { passive: false })
    el.addEventListener('pointerdown', onDown)
    el.addEventListener('pointermove', onMove)
    el.addEventListener('pointerup', onUp)
    el.addEventListener('pointercancel', onUp)
    el.addEventListener('click', onClick, true)
    el.addEventListener('dragstart', onDragStart)
    s.cleanup = () => {
      cancelAnimationFrame(s.frame)
      el.removeEventListener('wheel', onWheel)
      el.removeEventListener('pointerdown', onDown)
      el.removeEventListener('pointermove', onMove)
      el.removeEventListener('pointerup', onUp)
      el.removeEventListener('pointercancel', onUp)
      el.removeEventListener('click', onClick, true)
      el.removeEventListener('dragstart', onDragStart)
    }
    states.set(el, s)
  },
  unmounted(el) {
    states.get(el)?.cleanup()
    states.delete(el)
  },
}

/** Move a row by most of its width (the arrow buttons). */
export function scrollRowBy(el: HTMLElement | undefined, dir: 1 | -1) {
  if (!el) return
  el.scrollBy({ left: dir * el.clientWidth * 0.8, behavior: 'smooth' })
}
