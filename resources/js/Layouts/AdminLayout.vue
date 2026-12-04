<template>
    <div class="min-h-screen flex flex-col bg-gray-50 dark:bg-gray-950">
        <nav class="bg-slate-800 dark:bg-slate-950 text-white shadow-md border-b border-slate-700">
            <div class="page-shell">
                <div class="flex items-center justify-between h-14 gap-3">
                    <div class="flex items-center gap-3 min-w-0">
                        <MobileNav title="BaseCRM Admin" theme="slate" :links="mobileLinks">
                            <template #actions>
                                <div
                                    class="px-4 py-3 border-b border-white/10"
                                    role="group"
                                    aria-label="Тема"
                                >
                                    <div class="flex rounded-md border border-slate-600 p-0.5 bg-slate-900/50">
                                        <button
                                            v-for="option in themeOptions"
                                            :key="option.value"
                                            type="button"
                                            class="touch-target flex-1 px-2 py-2 text-sm font-medium rounded transition-colors text-slate-300 hover:text-white"
                                            :class="preference === option.value && 'bg-white/15 text-white'"
                                            @click="selectTheme(option.value)"
                                        >
                                            {{ option.label }}
                                        </button>
                                    </div>
                                </div>
                                <form @submit.prevent="logout">
                                    <button
                                        type="submit"
                                        class="touch-target w-full flex items-center gap-2 px-4 text-base font-medium text-slate-200 hover:text-white hover:bg-white/5 transition-colors"
                                    >
                                        Выйти
                                    </button>
                                </form>
                            </template>
                        </MobileNav>
                        <span class="text-lg font-bold tracking-tight truncate">BaseCRM Admin</span>
                    </div>

                    <div class="hidden md:flex items-center gap-5">
                        <Link href="/admin/tenants" class="text-sm font-medium text-slate-200">
                            Тенанты
                        </Link>
                    </div>

                    <div class="hidden md:flex items-center gap-4 shrink-0">
                        <div
                            class="inline-flex rounded-md border border-slate-600 p-0.5 bg-slate-900/50"
                            role="group"
                            aria-label="Тема"
                        >
                            <button
                                v-for="option in themeOptions"
                                :key="option.value"
                                type="button"
                                class="px-2.5 py-1 text-sm font-medium rounded transition-colors text-slate-300 hover:text-white whitespace-nowrap"
                                :class="preference === option.value && 'bg-white/15 text-white'"
                                @click="selectTheme(option.value)"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                        <form @submit.prevent="logout">
                            <button type="submit" class="text-slate-300 hover:text-white text-sm">
                                Выйти
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </nav>

        <div v-if="flash.message || flash.error" class="page-shell mt-4">
            <div v-if="flash.message" class="bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 text-green-800 dark:text-green-200 rounded-md px-4 py-3 text-sm">
                {{ flash.message }}
            </div>
            <div v-if="flash.error" class="bg-red-50 dark:bg-red-900/30 border border-red-200 dark:border-red-800 text-red-800 dark:text-red-200 rounded-md px-4 py-3 text-sm">
                {{ flash.error }}
            </div>
        </div>

        <main class="flex-1 page-shell py-6">
            <header v-if="$slots.header" class="mb-6">
                <slot name="header" />
            </header>
            <slot />
        </main>
        <ConfirmHost />
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { Link, usePage } from '@inertiajs/inertia-vue3'
import { Inertia } from '@inertiajs/inertia'
import ConfirmHost from '@/Components/ConfirmHost.vue'
import MobileNav from '@/Components/MobileNav.vue'
import { useTheme } from '@/composables/useTheme'

const page = usePage()
const { preference, setTheme } = useTheme()

const themeOptions = [
    { value: 'light', label: 'Светлая' },
    { value: 'dark', label: 'Тёмная' },
    { value: 'system', label: 'Как в системе' },
]

function selectTheme(value) {
    setTheme(value)
}

const flash = computed(() => ({
    message: page.props.value.flash?.message,
    error:   page.props.value.flash?.error,
}))

function isActive(path) {
    return window.location.pathname.startsWith(path)
}

const mobileLinks = computed(() => [
    { href: '/admin/tenants', label: 'Тенанты', active: isActive('/admin/tenants') },
])

function logout() {
    Inertia.post('/logout')
}
</script>
