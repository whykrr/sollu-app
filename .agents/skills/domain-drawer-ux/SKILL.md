---
name: domain-drawer-ux
description: >-
  Technical reference for Sollu App side drawer (<PopUpPage>), centralized async loading
  (DrawerSkeleton, DrawerErrorState, requestKey deduplication, AbortController), and
  Inertia v1-safe LIFO overlay history Back-button handling (overlay-history.js + Modal.vue).
  Activate when creating, migrating, or debugging PopUpPage drawers, async drawer fetching,
  shared form-options caching, modal-over-drawer stacking, or browser/mobile Back behavior.
---

# Domain Drawer UX & Overlay History Reference (Sollu App)

> Untuk tabel editable/read-only, Hybrid Inline Entry (`InlineItemAddRow`), navigasi keyboard & `Tab` lintas semua form, serta dropdown `@floating-ui/dom` di dalam `<PopUpPage>`, lihat skill `domain-table-form-ux`.

## 1. File Map
| Layer | File | Responsibility |
| :--- | :--- | :--- |
| Store | `resources/js/store/popup.js` | `status` state machine, `loader({ signal })`, `requestKey` dedup, `AbortController`, `requestSeq`, `retry()`, `updateHeader()` |
| Host | `resources/js/Components/UI/PopUpContainer.vue` | Maps `activePopUp` async props & `@retry` into `<PopUpPage>` |
| Shell | `resources/js/Components/UI/PopUpPage.vue` | Renders `<DrawerSkeleton>` / `<DrawerErrorState>` / dynamic child, sticky `#popUpFooter`, dirty guard, `overlay-history` registration, `Escape` guard |
| UI | `resources/js/Components/UI/DrawerSkeleton.vue` | Accessible (`role="status"`, `aria-live="polite"`) pulse placeholder: `variant="form \| detail \| table"` |
| UI | `resources/js/Components/UI/DrawerErrorState.vue` | Standard retry card (`title`, `message`, `@retry`) |
| Modal | `resources/js/Components/Notifications/Modal.vue` | LIFO `overlay-history` layer with `closeOnBack` (default `closeOnBackdrop && showClose`) |
| History | `resources/js/Support/overlay-history.js` | Capture-phase `popstate` guard + Inertia `success`/`navigate` hooks + `setTimeout(0)` coalescing |
| Boot | `resources/js/app.js`, `resources/js/cockpit.js` | Calls `initOverlayHistory()` once at bootstrap |
| Cache | `resources/js/Composable/useMasterFormOptionsCache.js` | Shared `inFlightPromise` without per-caller `AbortSignal` |

## 2. Async Drawer Contract (`usePopUpStore.open`)
Never `await axios.get(...)` before `popUpStore.open()`, never create `*Wrapper.vue` modules, and never use local spinners for initial drawer load.

```js
popUpStore.open({
    title: 'Detail Dokumen',
    subTitle: row.number ? `#${row.number}` : undefined,
    size: 'xl',
    component: DetailComponent,
    requestKey: `entity:detail:${row.id}`, // Dedupes rapid clicks while status === 'loading'
    skeleton: 'detail', // 'form' | 'detail' | 'table'
    errorTitle: 'Gagal Memuat Detail',
    props: { canViewCost: true },
    loader: async ({ signal }) => {
        const res = await axios.get(route('entity.show', row.id), { signal })
        const data = res.data?.data ?? res.data
        return {
            props: { initialData: data },
            subTitle: data?.number ? `#${data.number}` : undefined, // optional header update
        }
    },
})
```

### State Machine & Edge Cases
- **Same `requestKey` while `status === 'loading'`:** no-op (prevents duplicate HTTP requests).
- **Different `requestKey` while `status === 'loading'`:** aborts previous `AbortController`, increments `requestSeq`, swaps header/skeleton immediately, fetches new item.
- **Close during `loading`/`error`:** aborts immediately without dirty confirmation.
- **Error:** ignores abort errors (`CanceledError`, `AbortError`, `ERR_CANCELED`, `signal.aborted`); otherwise sets `status = 'error'` and keeps drawer open with `<DrawerErrorState>` + **Coba Lagi** (`retry()`) & **Tutup**.
- **Hydrated transition (Detail → Edit):** if full payload (e.g. `Array.isArray(item.items)`) is already loaded, omit `loader` so transition is 0ms with no refetch.
- **Post-mutation reload inside drawer:** accept initial payload via prop (`initialData` / `initialPayload` / `initialTemplates` / `initialCategories`), skip initial `onMounted` fetch when provided, and keep internal `reload()` for approve/void/pay/CRUD actions.
- **Forms with watchers + dirty guard:** hydrate fields → `await nextTick()` → `form.defaults()` → `isReady.value = true`.
- **Shared options cache (`useMasterFormOptionsCache`):** never pass a single drawer's `AbortSignal` into a shared `inFlightPromise`; closing drawer A must not cancel options for drawer B (`requestSeq` discards stale UI updates).

## 3. Overlay History & Inertia v1 `popstate` Mechanics
Inertia v1 (`@inertiajs/core`) listens on `window` `popstate` in the bubble phase and runs `swapComponent(..., { preserveState: false })`, which destroys and remounts the main page. Same-URL reloads/redirects also call `replaceState`, wiping custom markers.

### Invariants in `overlay-history.js`
1. **Clean URL + internal marker:** `history.pushState({ ...stripOverlayMeta(state), __solluOverlayDepth: depth }, '', location.href)` — no query/hash mutation.
2. **Capture-phase interception:** `window.addEventListener('popstate', handlePopState, true)` calls `event.stopImmediatePropagation()` when handling an active overlay or absorbing programmatic pops.
3. **1 history entry per drawer session:** swapping `componentKey` while `show === true` (Detail → Edit) does **not** push another entry.
4. **LIFO stacking (`PopUpPage` + `<Modal>`):** Back pops the top layer first; modals with `closeOnBackdrop: false` or `showClose: false` (unless `:close-on-back="true"`) return `false` from `onBack()` and trigger a synchronous re-push.
5. **Dirty Guard repush:** if `PopUpPage` is dirty on Back, `handleOverlayBack()` calls `requestClose(false)` (opening confirm modal at depth `n + 1`) and returns `false` so the drawer entry is re-pushed cleanly.
6. **Fresh Inertia state preservation:** on `router.on('success')` for the same `baseHref`, re-stamp `__solluOverlayDepth`. Before `window.history.go(-delta)`, save `savedFreshState = stripOverlayMeta(window.history.state)` and restore it via `replaceState` inside the absorbed `popstate` so form submit reloads never revert to stale page props.
7. **Same-tick coalescing:** `removeOverlay()` schedules `flushPendingHistory` via `setTimeout(..., 0)` so Vue sibling watchers (e.g. closing drawer + opening modal, or confirm-discard closing modal + drawer) coalesce into one net `history.go(-delta)` (or zero pops when swapped).
8. **URL navigation reset:** `router.on('navigate')` clears the stack silently (`onForceReset`) without calling `history.back()`.
9. **Escape guard:** `PopUpPage` checks `!modalStore.activeModal.isVisible && !hasOverlayAbove(overlayId)` so custom `<Modal>` dialogs block `Escape` from closing the drawer underneath.

## 4. Audit & Verification Checklist
- **Static audits:**
  - `grep -rn "CreateEditWrapper\|modalStore\.addNotification" resources/js/` → empty.
  - `grep -rn -B 8 "popUpStore\.open" resources/js/ | grep -E "axios\.get|fetch\("` → no blocking pre-open fetches.
  - `npm run lint` (0 errors) & `npm run build` (clean).
- **Manual browser checks (Chrome DevTools Slow 3G + mobile/PWA):**
  1. Instant drawer + matching skeleton (`form`/`detail`/`table`) + sticky **Tutup** button.
  2. Rapid double-click on same row → only 1 HTTP request in Network tab.
  3. Close while `pending` → request `(canceled)`, no error/toast.
  4. Block `.show` endpoint → `<DrawerErrorState>` appears; unblock + **Coba Lagi** recovers.
  5. Back on clean drawer → closes drawer, main page scroll/filters untouched (no remount).
  6. Back after Detail → Edit → closes straight to main page.
  7. Back on dirty form → modal opens; Back closes modal only; *Lanjut Mengisi* keeps next Back closing drawer; *Ya, Buang Perubahan* unwinds both with no empty history entry.
  8. Submit (`onSuccess` same-URL reload) → Refresh/Back retains fresh props.
  9. Standalone `<Modal>` closes on Back; `EmployeeCredentialsModal` stays open.
  10. Same-tick swap (`Cockpit/Invoice` `openRejectModal`) → Back closes `RejectReasonModal` safely.
