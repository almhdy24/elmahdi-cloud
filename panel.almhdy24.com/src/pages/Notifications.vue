<script setup lang="ts">
import PageAction from "../components/PageAction.vue"
import {useRoute} from 'vue-router'
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import PushPanel from '../components/PushPanel.vue'
import {ref,computed} from 'vue'
import {data,date,change} from '../api'
const route=useRoute()
const id=ref(0),open=ref(false),form=ref({app:'',title:'',body:'',days:7})
const tab=computed(()=>route.query.tab==='push'?'push':'inapp')
if(route.query.intent==='notify'&&data.value.apps.some(a=>a.scopes.includes('notices.read')))open.value=true
</script>
<template>
<nav class="tabs" aria-label="Notification types"><RouterLink :to="link('notifications')" :aria-current="tab==='inapp'?'page':undefined">In-app messages</RouterLink><RouterLink :to="link('notifications',{tab:'push'})" :aria-current="tab==='push'?'page':undefined">Push</RouterLink></nav>
<PushPanel v-if="tab==='push'"/>
<template v-else>
<div class="tools"><p>In-app messages are read from <code>/notices</code>.</p>
<PageAction v-if="data.apps.some(a=>a.scopes.includes('notices.read'))"><button class="primary" @click="open=true">Publish message</button></PageAction><RouterLink v-else :to="link('apps')">Turn on the <code>notices.read</code> scope</RouterLink></div>
<Grid :rows="data.notices" inline empty="No messages yet. Publish a message to show it inside your app." :headers="['App','Title','Body','Expires','Status']" :cells="n=>[n.app,n.title,n.body,date(n.expires),!n.active?'Withdrawn':n.expires*1000>Date.now()?'Active':'Expired']" v-slot="{row}">
<button v-if="row.active&&row.expires*1000>Date.now()" @click="id=row.id">Withdraw</button></Grid>
<Dialog confirm="Publish" v-if="open" title="Publish message" :submit="()=>change('notify',form)" @close="open=false">
<label>App<select required v-model="form.app"><option value="" disabled>Choose an app</option><option dir="auto" v-for="a in data.apps.filter(a=>a.scopes.includes('notices.read'))" :key="a.slug" :value="a.slug">{{a.name}}</option></select></label>
<label>Title<input dir="auto" v-model="form.title" required maxlength="120"></label><label>Body<textarea dir="auto" v-model="form.body" required maxlength="1500"/></label><label>Show for (days)<input type="number" v-model.number="form.days" min="1" max="90" required></label></Dialog>
<Dialog confirm="Withdraw message" tone="danger" v-if="id" title="Withdraw message?" :submit="()=>change('withdraw',{id})" @close="id=0"/>
</template>
</template>
