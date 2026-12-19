<script setup lang="ts">
import {ref,onMounted} from 'vue'
import {secret,secretMeta,secretTitle,forgetSecret,ctx,date} from '../api'
import CopyValue from './CopyValue.vue'
const dialog=ref<HTMLDialogElement>(),ack=ref(false)
onMounted(()=>dialog.value?.showModal())
function close(){if(ack.value)forgetSecret()}
</script>
<template>
<dialog ref="dialog" :aria-label="secretTitle" @cancel.prevent="close">
 <h2>{{secretTitle}}</h2>
 <bdi class="env" :data-env="ctx.env">{{ctx.env}}</bdi> <bdi v-if="secretMeta?.kind">{{secretMeta.kind==='server'?'مفتاح خادم (سرّي)':secretMeta.kind==='public'?'مفتاح عام للتطبيق':secretMeta.kind}}</bdi>
 <pre v-if="secretMeta?.scopes?.length">{{secretMeta.scopes.join(' · ')}}</pre>
 <CopyValue :value="secret" :message="secretMeta?.until?'رمز التفعيل: '+secret+'\nصالح حتى '+date(secretMeta.until):undefined"  :label="secretMeta?.until?'نسخ الرمز':'نسخ المفتاح'"/>
 <p v-if="secretMeta?.kind==='public'">يمكن تضمين هذا المفتاح في التطبيق. لا تضع مفاتيح الخادم <bdi dir="ltr">(ecs_)</bdi> داخل أي تطبيق أبداً.</p>
 <p v-else>لن تظهر هذه القيمة مرة أخرى.</p>
 <label class="check"><input v-model="ack" type="checkbox">{{secretMeta?.until?'نسخت الرمز وحفظته في مكان آمن':'نسخت المفتاح وحفظته في مكان آمن'}}</label>
 <button :disabled="!ack" @click="close">إغلاق</button>
</dialog>
</template>
