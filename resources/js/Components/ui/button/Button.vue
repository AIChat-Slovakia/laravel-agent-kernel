<script setup>
import { computed, useAttrs } from 'vue'
import { cn } from '@/lib/utils'

defineOptions({ inheritAttrs: false })

const props = defineProps({
    variant: {
        type: String,
        default: 'default',
        validator: (v) => ['default', 'secondary', 'ghost', 'destructive', 'outline', 'link', 'shopify'].includes(v),
    },
    size: {
        type: String,
        default: 'default',
        validator: (v) => ['default', 'sm', 'lg', 'icon'].includes(v),
    },
    as: {
        type: String,
        default: 'button',
    },
    disabled: Boolean,
})

const attrs = useAttrs()

const variantClasses = {
    default: 'bg-primary text-primary-foreground hover:bg-primary/90',
    secondary: 'bg-white border border-border text-foreground/60 hover:text-foreground hover:border-foreground/20 hover:bg-secondary',
    ghost: 'text-muted-foreground hover:text-foreground hover:bg-muted',
    destructive: 'bg-destructive text-white hover:bg-destructive/90',
    outline: 'border border-border bg-transparent text-foreground hover:bg-secondary',
    link: 'text-foreground underline-offset-4 hover:underline',
    shopify: 'bg-[#95bf47] text-white hover:bg-[#87b03e]',
}

const sizeClasses = {
    default: 'h-10 px-4 py-2 text-sm',
    sm: 'h-8 px-3 text-xs',
    lg: 'h-12 px-6 text-sm',
    icon: 'h-10 w-10',
}

const classes = computed(() =>
    cn(
        'inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-lg font-medium transition-all duration-200',
        'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
        'disabled:pointer-events-none disabled:opacity-40',
        'active:scale-[0.98]',
        variantClasses[props.variant],
        sizeClasses[props.size],
        attrs.class,
    )
)

const filteredAttrs = computed(() => {
    const { class: _, ...rest } = attrs
    return rest
})
</script>

<template>
    <a v-if="as === 'a'" v-bind="filteredAttrs" :class="classes">
        <slot />
    </a>
    <button v-else v-bind="filteredAttrs" :class="classes" :disabled="disabled">
        <slot />
    </button>
</template>
