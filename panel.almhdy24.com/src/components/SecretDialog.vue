<script setup lang="ts">
import {ref,onMounted} from 'vue'
import {secret,secretMeta,secretTitle,forgetSecret,ctx,date} from '../api'
import CopyValue from './CopyValue.vue'
import ConfigFiles from './ConfigFiles.vue'
const dialog=ref<HTMLDialogElement>(),ack=ref(false)
onMounted(()=>dialog.value?.showModal())
function close(){if(ack.value)forgetSecret()}
</script>
<template>
<dialog ref="dialog" :aria-label="secretTitle" @cancel.prevent="close">
 <h2>{{secretTitle}}</h2>
 <bdi class="env" :data-env="ctx.env">{{ctx.env}}</bdi> <bdi v-if="secretMeta?.kind">{{secretMeta.kind==='server'?'Server key (secret)':secretMeta.kind==='public'?'Public key for the app':secretMeta.kind}}</bdi>
 <pre v-if="secretMeta?.scopes?.length">{{secretMeta.scopes.join(' · ')}}</pre>
 <CopyValue :value="secret" :message="secretMeta?.until?'Activation code: '+secret+'\nValid until '+date(secretMeta.until):undefined"  :label="secretMeta?.until?'Copy code':'Copy key'"/>
 <ConfigFiles v-if="secretMeta?.kind==='public'&&secretMeta.app&&secret.startsWith('ecp_')" :app="secretMeta.app" :key-value="secret" :scopes="secretMeta.scopes"/>
 <p v-if="secretMeta?.kind==='public'">This public key goes inside your app. Secret keys (<code>ecs_</code>) are for servers only and never ship in an app.</p>
 <p v-else-if="secretMeta?.until">Give this code to the user. In the app they call <code>redeem(code)</code> once. It cannot be shown again, but you can issue a replacement from the license.</p>
 <p v-else>This value is not shown again.</p>
 <label class="check"><input v-model="ack" type="checkbox">{{secretMeta?.until?'I copied and saved the code':'I copied and saved the key'}}</label>
 <button :disabled="!ack" @click="close">Close</button>
</dialog>
</template>
