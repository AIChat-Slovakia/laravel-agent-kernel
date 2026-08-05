<script setup>
import { computed, useAttrs } from 'vue'
import { cn } from '@/lib/utils'

defineOptions({ inheritAttrs: false })

const props = defineProps({
    variant: {
        type: String,
        default: 'default',
        validator: (v) => ['default', 'secondary', 'outline'].includes(v),
    },
})

const attrs = useAttrs()

const variantClasses = {
    default: 'bg-primary text-primary-foreground',
    secondary: 'bg-secondary text-muted-foreground border border-border',
    outline: 'border border-border text-muted-foreground',
}

const classes = computed(() =>
    cn(
        'inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-xs font-medium',
        variantClasses[props.variant],
        attrs.class,
    )
)
</script>

<template>
    <span v-bind="{ ...attrs, class: undefined }" :class="classes">
        <slot />
    </span>
</template>
