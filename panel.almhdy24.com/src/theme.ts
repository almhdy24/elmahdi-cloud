// Theme choice: System, Light or Dark. Stored in localStorage (guarded) and applied as data-theme on <html>.
// "system" removes the attribute so prefers-color-scheme decides. Tokens do the rest (see style.css).
import {ref} from 'vue'
export type Theme='system'|'light'|'dark'
const KEY='cloud.theme'
function read():Theme{
 try{const v=localStorage.getItem(KEY);return v==='light'||v==='dark'?v:'system'}catch{return 'system'}
}
export const theme=ref<Theme>(read())
export function applyTheme(value:Theme=theme.value){
 if(typeof document==='undefined')return
 const root=document.documentElement
 if(value==='system')root.removeAttribute('data-theme');else root.setAttribute('data-theme',value)
}
export function setTheme(value:Theme){
 theme.value=value
 try{if(value==='system')localStorage.removeItem(KEY);else localStorage.setItem(KEY,value)}catch{}
 applyTheme(value)
}
