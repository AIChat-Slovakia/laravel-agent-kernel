<script setup>
import { ToastProvider, ToastRoot, ToastTitle, ToastDescription, ToastViewport } from 'radix-vue'
import { X } from 'lucide-vue-next'
import { cn } from '@/lib/utils'
import { useToast } from './use-toast'

const { toasts, dismiss } = useToast()
</script>

<template>
    <ToastProvider>
        <ToastRoot
            v-for="t in toasts"
            :key="t.id"
            :open="t.open"
            :duration="t.duration"
            @update:open="(v) => { if (!v) dismiss(t.id) }"
            :class="cn(
                'group pointer-events-auto relative flex w-full items-start gap-3 overflow-hidden rounded-xl border border-border bg-card p-4 pr-8 shadow-[0_12px_40px_rgba(0,0,0,0.16)] data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-80 data-[state=open]:slide-in-from-right-full',
                t.variant === 'destructive' && 'border-destructive/40',
            )"
        >
            <div class="flex-1">
                <ToastTitle v-if="t.title" class="text-sm font-semibold text-foreground">{{ t.title }}</ToastTitle>
                <ToastDescription v-if="t.description" class="text-sm text-muted-foreground">{{ t.description }}</ToastDescription>
            </div>
            <button
                type="button"
                class="absolute right-2 top-2 rounded-md p-1 text-muted-foreground opacity-0 transition-opacity hover:text-foreground group-hover:opacity-100 focus:opacity-100 focus:outline-none"
                @click="dismiss(t.id)"
            >
                <X class="h-4 w-4" />
            </button>
        </ToastRoot>
        <ToastViewport
            class="fixed bottom-0 right-0 z-[100] flex max-h-screen w-full flex-col gap-2 p-4 sm:max-w-sm"
        />
    </ToastProvider>
</template>
