# WEM Inquiry Cart 1.1.0-beta.3

2026-12-25 · 独立 WordPress 产品清单插件 · 本地测试版

适合没有在线支付流程的 B2B 产品目录。访客可以把不同款式加入同一张询价清单，再交给站点原有表单或独立询盘插件处理。无需 WooCommerce。

购物车负责加购、改数量、删除、清空和展示。单独启用即可工作，不加载询盘插件、邮件服务、主题专用函数或自定义字段插件。客户资料、询盘保存、分发和发送授权由接入方处理。停用接入方后，购物车仍可操作。

加购、修改和删除按顺序执行。15 秒超时后尝试只读同步，不自动重放写入。若提示结果未确认，刷新购物车核对后再操作。与 WP Inquiry Manager 1.0.0 一起使用时，未保存的类型默认跟随已选自定义产品类型。已有设置不会被覆盖。

## 文档与演示

[表单接入](docs/form-integration.md) · [独立测试示例](examples/form-integration/README.md) · [验收清单](docs/testing.md)

[HTML27：购物车前端交互预览](https://coowinit.github.io/responsive-html-templates/html27/index.html) · [HTML27 源码](https://github.com/coowinit/responsive-html-templates/tree/main/html27)

HTML27 使用浏览器演示数据，**不是**真实 WordPress 后端，不发送邮件。

## 安装与配置

将包含 `wem-inquiry-cart.php` 的插件目录放到 `wp-content/plugins/wem-inquiry-cart/` 并启用。无需安装示例。已有站点先在副本验证升级。

- 最低 WordPress 6.0、PHP 7.4。当前支持单站、数据库 transient 和可用的数据库命名锁。外部持久对象缓存、多站点暂不支持，快照和写入会返回错误。尚未完成真实数据库并发验收。
- 上传 ZIP，启用目录 wem-inquiry-cart。进入「设置 → Inquiry Cart」。网站需先注册公开产品类型，注册代码可来自插件或主题 functions.php，在页面及 admin-ajax.php 请求均须生效。
- 选项 wem_ic_settings 中，post_type 优先使用已保存值。没有设置时，两个候选中仅 product 存在则默认 product，其他情况默认 products。两者都存在或使用其他公开类型时请手动指定。只接受所选类型且已发布、可公开查看、无密码的内容。切换类型前先清理测试购物车，避免旧项目隐藏后仍占用名额。
- image_meta 默认 product_pic01，读取图片 URL，缺省使用特色图。cart_page 应指定显示购物车的公开已发布无密码页面，可使用模板或短代码。保存后检查实际跳转地址。未指定或失效时尝试识别路径 cart 且含 [cart] 或使用 inquiry-cart.php 模板的页面，链接取自 WordPress 固定链接。找不到时仅在有购物车区域的页面使用 #wic-cart-section，其他页面隐藏入口并在后台提示。auto_float 控制自动显示悬浮图标。
- 每个产品 ID 算一种，最多 20 种，每种 1–9999 件。重复添加累加，更新直接替换。请输入无前导零的正整数。超限时不写入、不自动截断。删除请用删除按钮。悬浮角标表示全车总件数，同一款连续加两次各 1 件显示 2。加购按钮显示该款累计件数。

| 短代码 | 用法 |
| --- | --- |
| `[add_to_cart]` | 使用循环中的产品 ID，每次加 1 |
| `[add_to_cart product_id="329" quantity="2"]` | 示例，每次增加 2 件，替换为本站 ID |
| `[cart]` | 显示清单、数量编辑及删除按钮 |
| `[mini_cart]` | 手动放置悬浮入口，与自动显示择一 |
| `[cart_summary]` | 只读摘要，不作为提交依据 |

## 对外接口和扩展约定

PHP 接入先用 function_exists 或 is_callable 探测能力。接口操作当前访问者的购物车，调用时应在发送响应头之前。无须直接读取 cookie 或修改 options。

| 接口 | 行为 |
| --- | --- |
| `wem_ic_get_cart_items()` | 展示数组，每行含 product_id、name、quantity、url、image。过滤不可用项目，不适合完整性校验 |
| `WEM_IC_Cart_Store::snapshot()` | 原始 items（ID 映射到数量）及 revision，失败返回 WP_Error。接入方应逐行验证并保留提交时的服务端版本 |
| `WEM_IC_Cart_Store::add($id,$qty)`、`update($id,$qty)`、`remove($id)` | 成功返回 true，错误返回 WP_Error。接入方负责请求校验 |
| `WEM_IC_Cart_Store::clear_if_revision($revision)` | 保存成功并核实回执后调用。true 表示已清空，false 表示不匹配或无需清空，WP_Error 表示无法确认。后两者均禁止改用强制清空 |
| `wem_ic_clear_cart()` | 原有无条件清空，仅用于明确手动清空。购物车自身不会因表单提交自动清空 |

前端脚本 assets/js/cart.js 通过带 nonce 的 WordPress AJAX 操作当前访客的购物车，动作前缀 wem_ic_，支持 state、add、update、remove、clear。保留响应 html、summary、count（总件数），新增 line_count（种类数）和 quantities（产品 ID 到数量的对象）。统计基于可展示行，PHP count() 仍返回总件数。

- `window.wemICGetQuantity(id)` 同步读取最近一次成功刷新结果，尚未加载为 null，未加购为 0。跨标签页数据可能滞后。
- `await window.wemICRefreshCart()` 只读刷新，成功应用为 true，失败或过期响应为 false。刷新会替换清单 DOM，勿在更新事件内循环刷新。
- 每次成功应用状态后向 document 派发 `wem-ic:updated`。detail 中有 quantities、lineCount、totalQuantity。扩展通过事件订阅，避免解析 HTML 或直接改写缓存。

```js
document.addEventListener('wem-ic:updated', ({ detail }) => {
  const qty = detail.quantities['329'] ?? 0;
  console.log(qty, detail.lineCount, detail.totalQuantity);
});
```

示例接入 WP Inquiry Manager 1.0.0 时，购物车页在 `[cart]` 之后单独放置 `[imw_lite_form type="cart"]`，两边的内容类型应一致。单品表单只借用当前产品数量，允许手改，不回写、不清车。整车询盘由接入方从服务端获取快照，确认保存后按原版本清空。失败或版本变化保留购物车。浏览器数据仅用于呈现或预填。

## 存储、升级和回滚

- Cookie wem_ic_cart 对应数据库 transient，最近一次写入起有效期 7 天。只存产品 ID、数量及修订号。旧 ID 数量映射可读取，下次写入更新为 revision 和 items。每次成功写入轮换版本，数量改回原值也无法复用旧回执。
- 同一购物车写操作通过 GET_LOCK 串行执行。首次插入检查锁持有者，后续 JOIN UPDATE 同时核对锁、原值字节和超时时间。失败不能认作成功。卸载删除 wem_ic_settings，访客购物车按时过期。
- 从 1.0.0 升级前备份插件、设置和测试库，关闭旧页面，覆盖同目录，清除页面和脚本缓存，重新核对产品类型。无需新表。旧购物车超过 20 种不会自动裁剪，先删至 20 种以内。联用旧询盘插件时其上限仍为 10 种、每种 99 件，请同步更新。
- 回滚前记录尚未提交的清单，关闭通知及旧标签页。恢复相匹配的插件和隔离测试库备份，清除测试浏览器 wem_ic_cart，联用时也清除 imw_lite_session。旧版无法完整表示 9999 件，不要让旧脚本继续操作新版购物车。勿在有新增业务数据的站点直接覆盖数据库。

## 从 v1.0.0 升级到 v1.1.0-beta.3

- 每款数量上限从 99 调整为 9999。每车最多 20 种，请先检查现有表单、邮件和导出逻辑能否处理四位数数量。
- 支持读取带版本的购物车快照。自定义表单应迁移到按版本清空，避免清掉其他标签页的新增产品。
- 角标显示总件数。产品 A 有 5 件、B 有 2 件时，A 按钮为 5，角标为 7，产品种类数为 2。
- 当前版本保留测试标记。请按验收清单验证数据库并发、页面缓存和真实站点兼容性，再决定是否发布正式版。
