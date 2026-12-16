---
name: domain-table-form-ux
description: >-
  Zero-scan technical reference for Sollu App universal form Tab/focus hygiene,
  unified @floating-ui/dom dropdowns, editable drawer tables, Hybrid Inline Entry,
  ERP/Spreadsheet keyboard navigation, and Hybrid Breakpoint responsive tables.
  Activate whenever building or modifying any form, dropdown, modal/drawer input flow,
  or line-item table.
---

# Domain Table, Form & Dropdown UX Reference (Sollu App)

## 1. File Map
| Layer | File | Responsibility |
| :--- | :--- | :--- |
| Keyboard (DD) | `resources/js/Composable/useDropdownKeyboard.js` | `activeIndex`, `ArrowUp`/`ArrowDown`, `Home`/`End`, `Enter`, `Escape`, 500ms typeahead, ARIA `activeDescendantId`, `scrollIntoView({ block: 'nearest' })` |
| Positioning | `resources/js/Composable/useFloatingDropdown.js` | `@floating-ui/dom` popover (`>= 640px`) / bottom sheet (`< 640px`), `close({ restoreFocus })`, capture-phase `Escape`, `shouldAutoFocusSearch()` |
| Portal Shell | `resources/js/Components/UI/DropdownOverlay.vue` | Teleported overlay marked `[data-dropdown-overlay]` (prevents table `focusout` flicker) |
| Keyboard (Grid) | `resources/js/Composable/useTableKeyboardNav.js` | Auto-binds `keydown`/`focusin`/`focusout`/`sollu-cell-advance` on `tbody`, vertical arrow nav, `activeRowContext`, duplicate highlight, sticky-aware horizontal auto-scroll |
| Dropdowns | `resources/js/Components/Form/{DropdownField,SearchableDropdownField,AsyncSelectField}.vue` | Unified stack (`data-dropdown-trigger`, sibling clear `tabindex="-1"`, `defineExpose({ focus, open, close })`) |
| Filter DD | `resources/js/Components/UI/Filter/FilterDropdown.vue` | Same `useFloatingDropdown` + `DropdownOverlay` + `useDropdownKeyboard` stack (`allOptionOffset`) |
| Inputs | `resources/js/Components/Form/{NumberField,TextField}.vue` | `NumberField`: `Enter`/`Escape`/`Home`/`End`/modifier shortcuts unlocked, `inputmode="decimal"`, `data-nav-vertical`, `selectOnFocus` (`suppressNextMouseUp`); both expose `focus()` |
| Table Wrap | `resources/js/Components/Tables/DrawerTableContainer.vue` | Zero nested vertical scroll, no wrapper `tabindex="0"`, mobile Active-Row Context Bar (`sm:hidden`), scroll-edge gradients (`ResizeObserver`/`MutationObserver`), `data-scrolled-x` |
| Inline Add | `resources/js/Components/Tables/InlineItemAddRow.vue` | Reusable `<tr data-nav-row="add">` async combobox (`resetOnSelect`, `@select`, `@duplicate`, `stickyItemCol`, `#option`/`#hint`) |
| Bulk Modal | `resources/js/Components/Inventory/ItemPickerModal.vue` | Secondary multi-select bulk picker (`extraParams`, supports `effective_stock`/`available_stock`/string `uom`) |
| CSS | `resources/css/app.css` | `.table-sticky-col` (static `< 640px`, sticky opaque `>= 640px` + `.is-row-active`/`.is-row-highlighted`), `[data-drawer-table-scroll] .form.sm` (`min-h-[38px]`, `1rem` on `< 640px`) |

## 2. Universal Tab & Keyboard Focus Contract (All Forms: Tier 1, 2, 3, Modals & Tables)
Applies to **every** form surface (flat forms, `<DisclosureSection>`, `<FormStepper>`, `<FormTabs>`, header metadata, inline tables, modals, `#popUpFooter`):
- **Linear DOM = Visual = `Tab` order:** Never use `tabindex > 0` and never place `tabindex="0"` on non-interactive wrappers (`<DrawerTableContainer>`, cards, scroll regions).
- **Skip secondary controls (`tabindex="-1"`):** Clear (`✕`) buttons, row delete buttons, tooltip triggers, and inline helper links (`"Pakai terakhir"`) MUST use `tabindex="-1"`.
- **No nested interactive elements:** Never nest `<button>`/`<a>` inside another `<button>`; place clear (`✕`) buttons as siblings inside `<div class="relative">`.
- **Input ergonomics:** `NumberField` never blocks `Enter`/`Escape`/`Home`/`End` or modifier shortcuts (`Ctrl/Cmd/Alt+A/C/V/X/Z`), defaults to `inputmode="decimal"`, and exposes `focus()`. Use `:select-on-focus="true"` inside editable tables (and recommended on default-`0`/pre-filled numeric fields in regular forms). `TextField` exposes `focus()`.
- **Visible focus ring (no `transition-all`):** `outline-none focus:outline-none focus:ring-2 focus:ring-inset focus:ring-main/20 focus:border-main transition-colors duration-200 ease-in-out`.
- **Desktop-only auto-focus:** Guard auto-focus of search/initial input with non-coarse pointer / `>= 640px` (`shouldAutoFocusSearch()`) so mobile never pops the virtual keyboard over the form. Collapsed `<DisclosureSection>` content must not remain tabbable.
- **Validation error & footer continuity:** On `422` validation failure, affected `<DisclosureSection>` auto-opens, `<FormStepper>`/`<FormTabs>` show error dots, and focus moves to the first invalid field (desktop). Natural `Tab` after the last form field reaches `#popUpFooter` actions (`Batal` → `handleCancel`).

## 3. Unified Dropdown Contract (`@floating-ui/dom`)
- All dropdowns (`DropdownField`, `SearchableDropdownField`, `AsyncSelectField`, `FilterDropdown`) share `useFloatingDropdown` + `DropdownOverlay` + `useDropdownKeyboard`. Never use raw `<select>` or custom `position: absolute` dropdown menus.
- **Portal-safe `Escape` & `Tab`:**
  - `Escape` closes only the dropdown (`stopImmediatePropagation` capture phase) and restores focus to `triggerRef`.
  - `Tab`/`Shift+Tab` inside teleported `#search` closes dropdown, restores focus to `triggerRef` (never escaping to end of `<body>`), and dispatches `CustomEvent('sollu-cell-advance', { bubbles: true, cancelable: true, detail: { delta: 1 | -1 } })` (consumed by `useTableKeyboardNav` inside tables; outside tables focus stays cleanly on `triggerRef`).
- **Keyboard-select auto-advance:** Selecting via `Enter` in `DropdownField`/`SearchableDropdownField` (and `AsyncSelectField` when `emitCellAdvance && !resetOnSelect`) restores focus to `triggerRef` and dispatches `sollu-cell-advance` (`delta: 1`). Ignored outside `useTableKeyboardNav`.
- **`DropdownField` parity:** Backward-compatible (`modelValue: String|Number|Boolean`), auto-searchable when `options.length > 6`, typeahead when non-searchable.
- **`AsyncSelectField` resilience:** Uses `AbortController` to cancel stale searches. Inline-add props: `disabledIds`, `disabledBadgeText`, `allowSelectDisabled`, `@duplicate`, `autoFocusTriggerOnClose`, `emitCellAdvance`.

## 4. Hybrid Inline Entry & ERP Table Keyboard Flow
- **Primary fast path:** Render table immediately once prerequisites (e.g. outlet) are ready, always showing `<InlineItemAddRow>` at the bottom of `<tbody>`. Do NOT hide empty tables behind popup-only empty states.
- **Secondary bulk path:** Keep `<ItemPickerModal>` behind an outline button **`Pilih Banyak`** (`extraParams` for `effective_date`, `channel`, `with_stock`).
- **Row order & duplicates:** Append via `push()` (not `unshift()`).
  - Sales (e.g. `InvoiceFormPopUp`): `allowSelectDisabled`, `disabledBadgeText="Sudah (+1)"`, `@duplicate` increments qty + calls `focusRowByDuplicate(idx, 0)`.
  - Inventory forms: `@duplicate` calls `focusRowByDuplicate(idx, colIdx)` without creating duplicates.
- **Transient numeric guard:** In manual `NumberField` `@update:model-value` handlers (e.g. `OpeningBalance` `target_qty`/`qty_delta`), guard `'' | '-' | '.' | '-.'` before `Number()` to prevent `NaN`.
- **Vue 3 multi-table ref trap:** For object-wrapped nav instances (`const aNav = useTableKeyboardNav(...)`), bind `<tbody :ref="el => (aNav.tableBodyRef.value = el)">` — NEVER `:ref="aNav.tableBodyRef"`.
- **Template `v-else` trap:** Never put `v-else` on `<DrawerTableContainer>` if its parent wrapper `<div>` already has `v-else`.

```vue
<DrawerTableContainer aria-label="Daftar barang" :active-row-context="activeRowContext">
    <table class="w-full text-xs text-left min-w-[820px] border-collapse">
        <thead class="bg-slate-50 border-b border-slate-200 text-slate-600 font-semibold whitespace-nowrap">
            <tr>
                <th class="px-2.5 py-2 min-w-[230px] table-sticky-col">Barang</th>
                <th class="px-2.5 py-2 min-w-[110px]">Qty</th>
                <th class="px-2.5 py-2 w-10 text-center">Aksi</th>
            </tr>
        </thead>
        <tbody ref="tableBodyRef" class="divide-y divide-slate-100 bg-white">
            <tr v-for="(item, idx) in form.items" :key="item.inventory_item_id || idx" :data-nav-row="idx" :class="rowNavClass(idx)">
                <td class="px-2.5 py-2 table-sticky-col">...</td>
                <td class="px-2 py-2"><NumberField v-model="item.qty" size="sm" :select-on-focus="true" :error="form.errors[`items.${idx}.qty`]" /></td>
                <td class="px-2 py-2 text-center"><button type="button" tabindex="-1" @click="removeItem(idx)">...</button></td>
            </tr>
            <InlineItemAddRow :has-index-column="false" :trailing-colspan="2" :api-url="searchUrl" :api-params="{ outlet_id: form.outlet_id }" :disabled-ids="ids" :allow-select-disabled="true" @select="onSelect" @duplicate="onDuplicate" />
        </tbody>
    </table>
</DrawerTableContainer>
```

## 5. Hybrid Breakpoint Contract (`< 640px` vs `>= 640px`)
| Breakpoint | Sticky Item Col | Row Identity | Input Sizing |
| :--- | :--- | :--- | :--- |
| Mobile `< 640px` | `static` (wide input area) | `activeRowContext` thin bar (`sm:hidden`) | `min-h-[38px]`, `1rem` (no iOS zoom) |
| Tablet `>= 640px` (overflow) | `sticky left-0` (opaque tint matching hover/active/highlight + right divider on `[data-scrolled-x="true"]`) | Sticky col + row highlight | `h-[30px]`, `text-xs` |
| Desktop wide (no overflow) | Full columns visible | Row highlight | `h-[30px]`, `text-xs` |

## 6. Reference Rollout Map (13 Forms)
- **Group A (Hybrid Inline Entry + Bulk):** `Transactions/Invoices/InvoiceFormPopUp`, `Inventory/OpeningBalance/OpeningBalanceFormPopUp` (+ `OpeningBalanceImportPopUp`), `Inventory/Purchase/Form`, `Inventory/Adjustment/AdjustmentFormPopUp`, `Inventory/Consumption/ConsumptionFormPopUp`, `Inventory/Transfer/TransferForm`, `Inventory/StockOpname/OpnameFormPopUp`, `Inventory/Conversion/ConversionFormPopUp` (3 mode nav instances, `onLastRowEnter`).
- **Group B (Pre-filled ERP Table):** `Inventory/Purchase/Receive`, `Inventory/Purchase/ReturnFormPopUp`, `Inventory/Transfer/TransferReceiveForm`, `Transactions/SalesReturns/SalesReturnFormPopUp`, `Inventory/LandedCost/LandedCostFormPopUp` (2 nav instances, `onLastRowEnter` auto `addCharge()`).

## 7. Verification Checklist
- `grep -rn "<select" resources/js/Pages/App/Inventory/ resources/js/Pages/App/Transactions/` → empty.
- `npx eslint <changed files>` (0 errors) & `npm run build` (clean).
- Browser check at `1440px`, `768px`, `375px`:
  1. **All forms (Tier 1/2/3 & modal/drawer):** `Tab`/`Shift+Tab` flows linearly across fields → `#popUpFooter` (never trapped on wrappers, never detours into clear `✕`/delete/helper links, never jumps to `<body>` from open dropdown `#search`).
  2. **Table item entry:** Type item → `↓`/`Enter` → focus lands in first editable cell (value auto-selected); `Enter` advances & last cell jumps to add row (auto-opens on desktop only); `ArrowUp`/`ArrowDown` moves vertically between numeric cells.
  3. **Dropdown `Escape` & focus ring:** `Escape` closes dropdown only (drawer stays open, focus returns to trigger) with visible `ring-inset` focus ring; mobile `< 640px` does not auto-focus search/pop keyboard unexpectedly.
  4. **Responsive table:** Mobile `< 640px` shows Active-Row Context Bar, no sticky squeeze, no iOS zoom; Tablet `768px` keeps sticky left col opaque with divider on scroll.
