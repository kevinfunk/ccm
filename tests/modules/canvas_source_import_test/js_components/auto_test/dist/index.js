// See https://project.pages.drupalcode.org/canvas/ for documentation on how to build a code component
import { jsx as _jsx } from "react/jsx-runtime";
const Component = ({ text = "Auto Test" })=>{
    return /*#__PURE__*/ _jsx("div", {
        className: "text-3xl",
        children: text
    });
};
export default Component;
