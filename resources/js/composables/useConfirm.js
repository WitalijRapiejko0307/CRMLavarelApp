import { reactive } from 'vue'

// Единый диалог подтверждения вместо нативного window.confirm.
// Использование: if (!(await confirmDialog({ title, message, confirmText, danger }))) return
export const confirmState = reactive({
    open: false,
    title: '',
    message: '',
    confirmText: 'Подтвердить',
    cancelText: 'Отмена',
    danger: false,
})

let resolver = null

export function confirmDialog(options = {}) {
    if (resolver) resolver(false)
    Object.assign(confirmState, {
        title: 'Подтвердите действие',
        message: '',
        confirmText: 'Подтвердить',
        cancelText: 'Отмена',
        danger: false,
        ...(typeof options === 'string' ? { message: options } : options),
        open: true,
    })
    return new Promise(resolve => { resolver = resolve })
}

export function resolveConfirm(result) {
    confirmState.open = false
    if (resolver) {
        resolver(result)
        resolver = null
    }
}
