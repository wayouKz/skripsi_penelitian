import{j as e}from"./app-CiM4L6E2.js";function _({historyJadwal:m,selectedNamaTahunAjaran:u="Tahun Ajaran Aktif"}){if(!m||m.length===0)return e.jsxs("div",{className:"flex flex-col items-center justify-center py-16 px-4 bg-gray-50 border-2 border-dashed border-gray-200 rounded-2xl",children:[e.jsx("i",{className:"fa fa-calendar-times-o text-4xl text-gray-300 mb-3"}),e.jsx("div",{className:"text-gray-500 font-medium text-sm",children:"Tidak ada jadwal yang tersedia."}),e.jsx("p",{className:"text-xs text-gray-400 mt-1 italic",children:"Silakan pilih kelas atau tahun ajaran lain."})]});const j=["Senin","Selasa","Rabu","Kamis","Jumat"],b=[{bg:"bg-primary-50",border:"border-primary-200",text:"text-primary-700"},{bg:"bg-purple-50",border:"border-purple-200",text:"text-purple-700"},{bg:"bg-yellow-50",border:"border-yellow-200",text:"text-yellow-700"},{bg:"bg-pink-50",border:"border-pink-200",text:"text-pink-700"},{bg:"bg-indigo-50",border:"border-indigo-200",text:"text-indigo-700"},{bg:"bg-orange-50",border:"border-orange-200",text:"text-orange-700"},{bg:"bg-primary-50",border:"border-primary-200",text:"text-primary-700"},{bg:"bg-rose-50",border:"border-rose-200",text:"text-rose-700"},{bg:"bg-primary-50",border:"border-primary-200",text:"text-primary-700"},{bg:"bg-cyan-50",border:"border-cyan-200",text:"text-cyan-700"},{bg:"bg-violet-50",border:"border-violet-200",text:"text-violet-700"},{bg:"bg-amber-50",border:"border-amber-200",text:"text-amber-700"}],h=a=>{if(!a)return b[0];let s=0;for(let t=0;t<a.length;t++)s+=a.charCodeAt(t);return b[s%b.length]},o=a=>{if(!a)return 0;const s=a.substring(0,5),[t,r]=s.split(":").map(Number);return t*60+r},g=new Map;m.forEach(a=>{if(a.jam_mulai&&a.jam_selesai){const s=a.jam_mulai.substring(0,5),t=a.jam_selesai.substring(0,5),r=`${s}-${t}`;g.has(r)||g.set(r,{key:r,jam_mulai:s,jam_selesai:t})}});const c=Array.from(g.values()).sort((a,s)=>o(a.jam_mulai)-o(s.jam_mulai)),y=a=>{if(!a||a.length===0)return[];const s=[...a].sort((r,l)=>o(r.jam_mulai)-o(l.jam_mulai)),t=[];return s.forEach(r=>{if(!r.jam_mulai||!r.jam_selesai)return;const l=r.jam_mulai.substring(0,5),n=r.jam_selesai.substring(0,5),d=c.findIndex(x=>x.jam_mulai===l&&x.jam_selesai===n);if(d===-1)return;const i=t.length>0?t[t.length-1]:null;i&&i.nama_kelas===r.nama_kelas&&o(i.jam_selesai)===o(l)?(i.jam_selesai=n,i.items.push(r),i.colSpan+=1,i.endIndex=d):t.push({nama_kelas:r.nama_kelas,jam_mulai:l,jam_selesai:n,startIndex:d,endIndex:d,colSpan:1,items:[r]})}),t};return e.jsxs("div",{className:"bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden",children:[e.jsxs("div",{className:"bg-primary-600 px-6 py-4 flex items-center justify-between",children:[e.jsx("h3",{className:"text-lg font-black text-white tracking-wide",children:"JADWAL MENGAJAR GURU"}),e.jsx("span",{className:"bg-primary-800 text-primary-100 text-xs font-bold px-3 py-1 rounded-full",children:u})]}),e.jsx("div",{className:"p-6 overflow-x-auto bg-gray-50/50",children:e.jsxs("table",{className:"w-full border-collapse min-w-max",children:[e.jsx("thead",{children:e.jsxs("tr",{className:"bg-gray-100 border-b border-gray-200 text-center",children:[e.jsx("th",{className:`
                                    p-3
                                    font-extrabold
                                    text-gray-700
                                    text-xs
                                    uppercase
                                    tracking-wide
                                    border-r
                                    border-gray-200
                                    w-32
                                    left-0
                                    bg-gray-100
                                    z-10
                                `,children:"Hari / Jam"}),c.map((a,s)=>e.jsx("th",{className:`
                                            p-3
                                            border-r
                                            border-gray-200
                                            min-w-[180px]
                                        `,children:e.jsxs("div",{className:"font-extrabold text-gray-800 text-xs",children:[a.jam_mulai," - ",a.jam_selesai]})},s))]})}),e.jsx("tbody",{children:j.map(a=>{const s=m.filter(n=>n.hari===a),t=y(s);if(t.length===0)return e.jsxs("tr",{className:"border-b border-gray-200",children:[e.jsx("td",{className:`
                                                    p-3
                                                    font-extrabold
                                                    text-gray-800
                                                    text-xs
                                                    uppercase
                                                    tracking-wide
                                                    bg-gray-50
                                                    border-r
                                                    border-gray-200
                                                    text-center
                                                    sticky
                                                    left-0
                                                    z-10
                                                `,children:a}),e.jsx("td",{colSpan:c.length,className:`
                                                    text-gray-300
                                                    text-xs
                                                    italic
                                                    text-center
                                                    py-6
                                                `,children:"Tidak ada jadwal"})]},a);const r=[];let l=0;return t.forEach((n,d)=>{if(n.startIndex>l){const x=n.startIndex-l;r.push(e.jsx("td",{colSpan:x,className:`
                                                        p-2
                                                        border-r
                                                        border-gray-200
                                                        text-center
                                                        align-middle
                                                    `,children:e.jsx("div",{className:"text-gray-300 text-xs italic py-4",children:"-"})},`empty-${d}`))}const i=h(n.nama_kelas),p=[...new Set(n.items.map(x=>x.nama_mapel))];r.push(e.jsx("td",{colSpan:n.colSpan,className:`
                                                    p-2
                                                    border-r
                                                    border-gray-200
                                                    align-middle
                                                `,children:e.jsxs("div",{className:`
                                                        ${i.bg}
                                                        ${i.border}
                                                        border
                                                        rounded-xl
                                                        p-3
                                                        shadow-sm
                                                        hover:shadow-md
                                                        transition-all
                                                        min-h-[85px]
                                                        flex
                                                        flex-col
                                                        justify-center
                                                    `,children:[e.jsxs("div",{className:`
                                                            font-mono
                                                            text-[10px]
                                                            text-gray-500
                                                            mb-1
                                                            text-center
                                                        `,children:[n.jam_mulai," -"," ",n.jam_selesai]}),e.jsx("div",{className:`
                                                            font-bold
                                                            text-gray-900
                                                            text-xs
                                                            text-center
                                                        `,children:p.join(" / ")}),e.jsxs("div",{className:`
                                                            text-[11px]
                                                            font-bold
                                                            ${i.text}
                                                            text-center
                                                            mt-1
                                                        `,children:["Kelas ",n.nama_kelas]}),n.items[0]?.nama_guru&&e.jsxs("div",{className:`
                                                                text-[10px]
                                                                text-gray-500
                                                                text-center
                                                                mt-1
                                                            `,children:[e.jsx("i",{className:"fa fa-user-circle mr-1"}),n.items[0].nama_guru]})]})},`group-${d}`)),l=n.endIndex+1}),l<c.length&&r.push(e.jsx("td",{colSpan:c.length-l,className:`
                                                p-2
                                                border-r
                                                border-gray-200
                                                text-center
                                                align-middle
                                            `,children:e.jsx("div",{className:"text-gray-300 text-xs italic py-4",children:"-"})},"empty-last")),e.jsxs("tr",{className:`
                                            border-b
                                            border-gray-200
                                            hover:bg-gray-50/80
                                        `,children:[e.jsx("td",{className:`
                                                p-3
                                                font-extrabold
                                                text-gray-800
                                                text-xs
                                                uppercase
                                                tracking-wide
                                                bg-gray-50
                                                border-r
                                                border-gray-200
                                                text-center
                                                left-0
                                                z-10
                                            `,children:a}),r]},a)})})]})})]})}export{_ as default};
