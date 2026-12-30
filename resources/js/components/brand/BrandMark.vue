<script setup lang="ts">
import mark from '@/components/dash/assets/serveros-mark.svg?raw';

// The product mark, in one place. A fork changes the SVG asset and the brand config; the
// name comes from config/serveros.php (brand.name), shared as page.props.name.
</script>

<template>
    <span aria-hidden="true" v-html="mark" />
</template>
