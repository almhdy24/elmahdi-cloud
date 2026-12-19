<script setup lang="ts">
import {link} from '../api'
import Grid from '../components/Grid.vue'
import Dialog from '../components/Dialog.vue'
import {ref,computed,watch} from 'vue'
import {useRoute} from 'vue-router'
import {data,service,ctx,change,refresh,date,type License} from '../api'
const route=useRoute()
const active=computed(()=>!!data.value?.licenses&&service('licenses'))
const user=computed(()=>active.value&&service('auth')?data.value.users.find(u=>u.id===route.query.user)?.id:'')
const fresh=(subject='')=>({label:'',subject,mode:subject?'account':'device',hardware:'off',fingerprint:'',features:['pro'],permanent:false,seats:1,days:30})
const f=ref(fresh(user.value)),op=ref(user.value?'issue':''),current=ref<License>(),seat=ref(''),days=ref(30),q=ref(ctx.search)
const guards=ref(['database','storage'].filter(s=>service('require_'+s)))
watch(user,id=>{if(id&&!op.value){f.value=fresh(id);op.value='issue'}})
watch(()=>data.value?.selected.version,()=>{
 if(!data.value?.licenses)return
 if(op.value!=='policy')guards.value=['database','storage'].filter(s=>service('require_'+s))
})
const custom=ref('')
function addFeature(){
 const feature=custom.value.trim()
 if(!/^[a-z][a-z0-9_]{0,39}$/.test(feature))return
 if(!f.value.features.includes(feature))f.value.features.push(feature)
 custom.value=''
}
const names:Record<string,string>={account:'Account',device:'Device',combined:'Account + Device'}
const states:Record<string,string>={active:'Active',pending:'Pending',expired:'Expired',revoked:'Revoked'}
const verbs:Record<string,string>={issue:'Issue license',invite:'Issue code',extend:'Extend license',release:'Release device',cancel:'Cancel code',revoke:'Revoke license',policy:'Save policy'}
const actions:Record<string,string>={issue:'Issue license',policy:'License policy',invite:'Issue a replacement code',cancel:'Cancel code',release:'Release device',extend:'Extend license',revoke:'Revoke license permanently'}
const pending=computed(()=>!!current.value&&(current.value.code_until||0)*1000>Date.now())
const canInvite=computed(()=>{const l=current.value;return l&&!l.revoked&&l.status!=='expired'&&(l.mode==='account'?!l.subject:l.devices.length<l.seats)})
function search(offset=0){ctx.search=q.value;ctx.offset=offset;return refresh()}
async function save(password:string){
 const v=f.value
 if(op.value==='policy')return change('license-policy',{password,guards:guards.value})
 if(op.value==='issue')return change('license',{...v,op:'issue',password,subject:v.mode==='device'?'':v.subject,
  hardware:v.mode==='account'?'off':v.hardware,fingerprint:v.hardware==='pinned'&&v.mode!=='account'?v.fingerprint:'',
  seats:v.mode==='account'?0:v.hardware==='pinned'?1:v.seats,features:v.features,days:v.permanent?0:v.days})
 return change('license',{op:op.value,password,id:current.value?.id,seat:seat.value,days:days.value})
}
</script>
<template>
<div class="empty" v-if="!active">Licenses is off. Turn it on in <RouterLink :to="link('settings')">Project settings</RouterLink> and add the <code>licenses.use</code> scope to an app.</div>
<template v-else>
<form class="tools" @submit.prevent="search()"><input type="search" v-model="q" placeholder="Name, license ID or user" aria-label="Search licenses" maxlength="80">
<button>Search</button><button type="button" @click="op='policy'">License policy</button><button type="button" class="primary" data-act="lic-issue" @click="f=fresh();custom='';op='issue'">Issue license</button></form>
<p class="hint">Licenses belong to the environment. The selected app decides which users you can bind.</p>
<Grid :rows="data.licenses" :headers="['License','Binding','Features','Devices','Status','Expires']" :cells="r=>[r.label,names[r.mode],r.features.join(', '),r.seats?r.devices.length+' / '+r.seats:'—',states[r.status],r.expires?date(r.expires):'Never']" v-slot="{row}"><button data-act="lic-detail" @click="current=row;op='detail'">Manage</button></Grid>
<div class="tools"><button v-if="ctx.offset" @click="search(ctx.offset-25)">Previous</button><button v-if="data.more" @click="search(ctx.offset+25)">Next</button></div>
<h2>Recent activity</h2><Grid :rows="data.events" :headers="['License','Action','Time']" :cells="r=>[r.label,r.action,date(r.created)]"/>
<Dialog v-if="op==='detail'&&current" :title="current.label" @close="op=''">
<p>{{names[current.mode]}} · {{states[current.status]}} · {{current.hardware}}</p><pre>{{current.id}}</pre>
<template v-if="current.subject"><p>User</p><pre>{{data.users.find(u=>u.id===current?.subject)?.email||current.subject}}</pre></template>
<Grid v-if="current.seats" :rows="current.devices" :headers="['Device','Redeem']" :cells="d=>[d.name,date(d.created)]" v-slot="{row}">
<button @click="seat=row.id;op='release'">Release</button></Grid>
<p v-if="pending">The code is valid until {{date(current.code_until||0)}}</p>
<div v-if="!current.revoked" class="tools"><button v-if="canInvite" @click="op='invite'">{{pending?'Replace code':'Issue code'}}</button>
<button v-if="pending" @click="op='cancel'">Cancel code</button><button v-if="current.expires" @click="op='extend'">Extend</button>
<button class="danger" @click="op='revoke'">Revoke license</button></div>
</Dialog>
<Dialog v-else-if="op" :confirm="verbs[op]" :tone="op==='revoke'?'danger':'default'" :title="actions[op]" :description="op==='revoke'?'The license stops working on every device. This cannot be undone.':undefined" password :submit="save" @close="op=''">
<template v-if="op==='issue'">
<div class="tools">
<button type="button" @click="f.mode='device';f.seats=1;f.hardware='off'">Single-device license</button>
<button type="button" v-if="service('auth')" @click="f.mode='account'">Account license</button></div>
<small>Device: needs an installation key and no sign-in.</small>
<small>Account: features follow the user wherever they sign in.</small>
<small>Account + Device: requires both the user and the device.</small>
<label>License name<input required name="label" v-model.trim="f.label" maxlength="80"></label>
<small v-if="!service('auth')">Binding to a user needs Authentication turned on in Project settings.</small><label>Binding<select name="mode" v-model="f.mode"><option v-for="(title,key) in names" :key="key" :value="key" :disabled="key!=='device'&&!service('auth')">{{title}}</option></select></label>
<label v-if="f.mode!=='device'">User<select v-model="f.subject" name="subject"><option value="">First user who redeems the code</option><option v-for="u in data.users" :key="u.id" :value="u.id">{{u.email}} {{u.verified?'':' · unconfirmed'}}</option></select></label>
<template v-if="f.mode!=='account'"><label>Hardware ID<select v-model="f.hardware" name="hardware"><option value="off">No fingerprint</option><option value="required">Bind on redeem</option><option value="pinned">Pinned fingerprint</option></select></label>
<label v-if="f.hardware==='pinned'">SHA-256 fingerprint<input name="fingerprint" class="mono" v-model.trim="f.fingerprint" required pattern="[a-f0-9]{64}"></label>
<label v-else>Seats<input v-model.number="f.seats" type="number" required min="1" max="25"></label>
<small>Each code activates one device.</small></template>
<fieldset><legend>Features</legend><div class="chips">
 <label class="check" v-for="feature in new Set(['pro','database','storage','ai',...f.features])" :key="feature"><input type="checkbox" v-model="f.features" :value="feature" :required="!f.features.length">{{feature}}</label>
</div><div class="tools"><input dir="ltr" placeholder="custom_feature" aria-label="Custom feature" pattern="[a-z][a-z0-9_]{0,39}" v-model="custom" @keydown.enter.prevent="addFeature"><button type="button" @click="addFeature">Add</button></div></fieldset>
<div class="tools"><label class="check"><input type="radio" :value="true" v-model="f.permanent">Permanent</label>
<label class="check"><input type="radio" :value="false" v-model="f.permanent">Fixed duration</label></div>
<label v-if="!f.permanent">Duration in days<input name="days" type="number" required min="1" max="3650" v-model.number="f.days"></label></template>
<template v-else-if="op==='policy'"><p>Require a license with the matching feature for each service. Storage covers Local and R2.</p><label v-for="key in ['database','storage']" :key="key" class="check"><input type="checkbox" v-model="guards" :value="key">{{key}}</label></template>
<template v-else><p>{{current?.label}}</p>
<label v-if="op==='extend'">Extra days<input type="number" v-model.number="days" required min="1" max="3650"></label>
<p v-else class="warning">{{op==='revoke'?'Access stops on every bound device.':'Any pending code for this license is cancelled.'}}</p></template>
</Dialog></template>
</template>
