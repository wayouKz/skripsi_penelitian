import{j as t}from"./app-CiM4L6E2.js";function d({checked:s=!1,onChange:n,disabled:c=!1,loading:e=!1,variant:m="switch",onLabel:r="",offLabel:l="",name:a,valueOn:o=1,valueOff:x=0}){const i=c||e,p=()=>{!i&&n&&n(!s)};return m==="button"?t.jsxs(t.Fragment,{children:[a&&t.jsx("input",{type:"hidden",name:a,value:s?o:x}),t.jsxs("button",{type:"button",disabled:i,onClick:p,className:`
                        inline-flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-medium transition
                        ${s?"bg-primary-500 text-white":"bg-gray-100 text-gray-600"}
                        ${i?"cursor-not-allowed opacity-50":"hover:scale-[1.02]"}
                    `,children:[e?t.jsx("i",{className:"fa fa-spinner fa-spin"}):t.jsx("i",{className:`fa ${s?"fa-check-circle":"fa-times-circle"}`}),t.jsx("span",{children:e?"Loading...":s?r:l})]})]}):t.jsxs("div",{className:"flex items-center gap-2",children:[a&&t.jsx("input",{type:"hidden",name:a,value:s?o:x}),t.jsx("button",{type:"button",disabled:i,onClick:p,className:`
                    relative inline-flex h-6 w-11 items-center rounded-full transition
                    ${s?"bg-primary-500":"bg-gray-300"}
                    ${i?"cursor-not-allowed opacity-50":""}
                `,children:t.jsx("span",{className:`
                        inline-block h-4 w-4 transform rounded-full bg-white transition
                        ${s?"translate-x-6":"translate-x-1"}
                    `})}),t.jsx("span",{className:"text-sm text-gray-600",children:e?"Loading...":s?r:l})]})}export{d as S};
