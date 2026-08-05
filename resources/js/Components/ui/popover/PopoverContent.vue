<script setup>
import { PopoverContent, PopoverPortal, useForwardPropsEmits } from 'radix-vue'
import { computed, useAttrs } from 'vue'
import { cn } from '@/lib/utils'

defineOptions({ inheritAttrs: false })

const props = defineProps({
    align: { type: String, default: 'center' },
    side: { type: String, default: 'bottom' },
    sideOffset: { type: Number, default: 8 },
    avoidCollisions: { type: Boolean, default: true },
})
const emits = defineEmits([
    'escapeKeyDown', 'pointerDownOutside', 'focusOutside', 'interactOutside', 'openAutoFocus', 'closeAutoFocus',
])

const attrs = useAttrs()
const forwarded = useForwardPropsEmits(props, emits)
</script>

<template>
    <PopoverPortal>
        <PopoverContent
            v-bind="{ ...forwarded, ...attrs }"
            :class="cn(
                'z-50 w-72 rounded-xl border border-border bg-card p-4 text-card-foreground shadow-[0_12px_40px_rgba(0,0,0,0.16)] outline-none data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0 data-[state=closed]:zoom-out-95 data-[state=open]:zoom-in-95',
                attrs.class,
            )"
        >
            <slot />
        </PopoverContent>
    </PopoverPortal>
</template>
