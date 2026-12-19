<script setup lang="ts">
import ErrorChip from '../components/ErrorChip.vue'
import {ref} from 'vue'
import {useRouter,useRoute} from 'vue-router'
import {session,request,run,busy,error,errorCode,local} from '../api'
const pass=ref(''),otp=ref(''),remember=ref(false)
const router=useRouter(),route=useRoute()
async function login(){
 await run(async()=>{
  await request('login',{password:pass.value,otp:otp.value,remember:remember.value})
  session.value=true;pass.value='';otp.value=''
  const next=String(route.query.to||'')
  await router.replace(/^\/(?:p\/|[a-z]+(?:\?|$))/.test(next)?next:'/overview')
 })
}
</script>
<template><div id="login"><div class="login-box"><form id="signin" @submit.prevent="login">
<div class="brand" dir="ltr"><b>EC</b> Elmahdi Cloud</div><h1>دخول المالك</h1><p>{{local?'نسخة محلية · بيانات مستقلة':'لوحة إدارة خاصة'}}</p>
<label>كلمة المرور<input name="password" v-model="pass" dir="ltr" type="password" autocomplete="current-password" required></label>
<label>رمز المصادقة<input name="otp" v-model="otp" dir="ltr" inputmode="numeric" maxlength="6" autocomplete="one-time-code" pattern="[0-9]{6}" required></label>
<label class="check"><input type="checkbox" v-model="remember"> تذكّر هذا الجهاز لمدة ٣٠ يوماً</label>
<p role="alert" class="error-text">{{error}} <ErrorChip/></p><button :disabled="busy" class="primary">تسجيل الدخول</button></form></div></div></template>
