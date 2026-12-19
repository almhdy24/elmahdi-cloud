<script setup lang="ts">
// variant: default | primary | danger | quiet. `loading` disables the button and shows a spinner and the loading label.
withDefaults(defineProps<{variant?:'default'|'primary'|'danger'|'quiet';loading?:boolean;loadingLabel?:string;type?:'button'|'submit'}>(),{variant:'default',type:'button'})
</script>
<template><button class="ui-btn" :class="'ui-btn-'+variant" :type="type" :disabled="loading||undefined" :aria-busy="loading||undefined"><span v-if="loading" class="ui-spin" aria-hidden="true"/><slot v-if="!loading||!loadingLabel"/><template v-else>{{loadingLabel}}</template></button></template>
