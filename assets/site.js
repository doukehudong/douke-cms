/* 兜客AI CMS · 前台交互：询盘浮窗 / 举报 / 我的反馈 */
(function () {
  var BASE = (window.DK_BASE || "").replace(/\/+$/, "");
  function $(id) { return document.getElementById(id); }
  function post(url, data) {
    var fd = new FormData();
    for (var k in data) if (data.hasOwnProperty(k)) fd.append(k, data[k]);
    return fetch(BASE + url, { method: "POST", body: fd }).then(function (r) { return r.json(); });
  }
  /* 弹窗内提示：错误用非阻塞横条，成功用覆盖面板（停留更久，避免客户看不到） */
  function dkErrBar(box, msg, ms) {
    if (!box) { dkToast(msg, false); return; }
    var old = box.querySelector(".dk-errbar"); if (old) old.remove();
    var d = document.createElement("div");
    d.className = "dk-errbar";
    d.textContent = msg;
    box.insertBefore(d, box.firstChild);
    setTimeout(function () { if (d.parentNode) d.parentNode.removeChild(d); }, ms || 5000);
  }
  function dkResPanel(box, msg, onClose, ms) {
    if (!box) { dkToast(msg, true); if (onClose) onClose(); return; }
    var old = box.querySelector(".dk-res"); if (old) old.remove();
    var d = document.createElement("div");
    d.className = "dk-res";
    d.innerHTML = '<div class="dk-res-ic">✓</div><div class="dk-res-t">' + msg + '</div><button type="button" class="dk-res-btn">好的</button>';
    var done = false;
    function close() { if (done) return; done = true; if (d.parentNode) d.parentNode.removeChild(d); if (onClose) onClose(); }
    d.querySelector(".dk-res-btn").onclick = close;
    box.appendChild(d);
    setTimeout(close, ms || 9000);
  }

  /* 顶部悬浮提示（替代原生 alert，仅作兜底） */
  window.dkToast = function (msg, ok) {
    var old = document.querySelector(".dk-toast"); if (old) old.remove();
    var t = document.createElement("div");
    t.className = "dk-toast" + (ok === false ? " err" : "");
    t.innerHTML = '<span class="ic">' + (ok === false ? "✕" : "✓") + '</span><span>' + msg + "</span>";
    document.body.appendChild(t);
    setTimeout(function () { t.classList.add("on"); }, 10);
    setTimeout(function () { t.classList.remove("on"); setTimeout(function () { t.remove(); }, 300); }, 2800);
  };
  /* 手机号：11 位、1 开头、第二位 3-9 */
  function isPhone(v) { return /^1[3-9]\d{9}$/.test(v); }

  /* ---- 询盘浮窗 ---- */
  window.dkInqToggle = function () {
    var w = $("dkInq"); if (!w) return;
    w.classList.toggle("collapsed");
    var off = w.classList.contains("collapsed");
    var b = w.querySelector(".min"); if (b) b.textContent = off ? "+" : "－";
    /* 展开时隐藏右下角图标组，避免与浮窗重叠；收起后图标重新出现 */
    document.body.classList.toggle("dk-inq-open", !off);
  };
  /* v2026.11.06 打开询盘浮窗（底部固定条「在线留言」/ 右下角留言图标用） */
  window.dkInqOpen = function () {
    var w = $("dkInq"); if (!w) return;
    w.classList.remove("collapsed");
    var b = w.querySelector(".min"); if (b) b.textContent = "－";
    document.body.classList.add("dk-inq-open");
  };
  /* v2026.11.06 移动端（<640px）询盘浮窗默认收起：展开时占近半屏糊在正文上，
     需要时点底条「在线留言」或浮窗标题条展开 */
  if (window.matchMedia && window.matchMedia("(max-width:640px)").matches) {
    var _w = $("dkInq");
    if (_w && !_w.classList.contains("collapsed")) {
      _w.classList.add("collapsed");
      var _mb = _w.querySelector(".min"); if (_mb) _mb.textContent = "+";
    }
  }
  /* v2026.11.06 返回顶部按钮：滚动超过一屏才出现 */
  (function () {
    var btn = document.getElementById("dkTop"); if (!btn) return;
    function sync() {
      if ((window.scrollY || document.documentElement.scrollTop || 0) > 400) btn.classList.add("on");
      else btn.classList.remove("on");
    }
    window.addEventListener("scroll", sync, { passive: true });
    sync();
  })();

  /* v2026.11.06 右下角图标组自动避让页面底部文字（用户拍板：不要页面末尾大留白）。
     参照物 = 内容声明条；无声明条时用页脚。声明条/页脚进入视口时，把整组图标平滑上移到它上方；
     离开视口后回到熟悉的右下角。抬升量写入 --dk-fab-lift，由 site.css 的 .dk-fabs bottom 引用。 */
  (function () {
    function sync() {
      var mobile = window.matchMedia && window.matchMedia("(max-width:640px)").matches;
      var lift = 0;
      if (mobile) {
        var anchor = $("dkDbar") || document.querySelector(".dk-footer");
        /* 无底部固定条时 --mbar-h 合法值为 0px，不能用 || 兜底（会把 0 误判成 51） */
        var mhRaw = parseFloat(getComputedStyle(document.documentElement).getPropertyValue("--mbar-h"));
        var mh = isNaN(mhRaw) ? 51 : mhRaw;
        if (anchor) {
          var r = anchor.getBoundingClientRect();
          if (r.top < window.innerHeight && r.bottom > 0) {
            /* 图标组底边 = 视口高 - (mh + 12 + lift)，要求它落在参照物顶边之上再留 10px 间隙 */
            lift = Math.max(0, Math.ceil(window.innerHeight - r.top - mh - 12 + 10));
            lift = Math.min(lift, Math.max(0, window.innerHeight - 140));
          }
        }
      }
      document.documentElement.style.setProperty("--dk-fab-lift", lift + "px");
    }
    window.addEventListener("scroll", sync, { passive: true });
    window.addEventListener("resize", sync);
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", sync);
    else sync();
  })();
  window.dkInqSubmit = function (btn) {
    var w = $("dkInq"); if (!w) return;
    var data = { site_id: w.dataset.site || 0 };
    var ok = true;
    w.querySelectorAll("[data-field]").forEach(function (el) {
      var k = el.dataset.field, v = (el.value || "").trim();
      if (el.dataset.required === "1" && v === "") { ok = false; el.style.borderColor = "#ef4444"; }
      else { el.style.borderColor = ""; }
      data[k] = v;
    });
    if (!ok) { dkErrBar(w.querySelector(".dk-inq-body"), "请填写完整必填项"); return; }
    /* 手机号严格校验：填了（或必填）就必须是有效的 11 位手机号 */
    var phoneEl = w.querySelector('[data-field="phone"]');
    if (phoneEl) {
      var pv = (phoneEl.value || "").trim();
      if (pv !== "" || phoneEl.dataset.required === "1") {
        if (!isPhone(pv)) {
          phoneEl.style.borderColor = "#ef4444"; phoneEl.focus();
          dkErrBar(w.querySelector(".dk-inq-body"), "手机号格式不正确，请输入 11 位有效手机号");
          return;
        }
      }
    }
    btn.disabled = true; btn.textContent = "提交中…";
    post("/lead.php", data).then(function (j) {
      if (j.ok) {
        // 成功提示直接显示在询盘浮窗内，停留 9 秒（客户不会错过）
        dkResPanel(w.querySelector(".dk-inq-body"), "提交成功，我们会尽快联系您", null, 9000);
        w.querySelectorAll("[data-field]").forEach(function (el) { el.value = ""; el.style.borderColor = ""; });
      } else {
        dkErrBar(w.querySelector(".dk-inq-body"), j.msg || "提交失败，请稍后重试");
      }
    }).catch(function () { dkErrBar(w.querySelector(".dk-inq-body"), "提交失败，请检查网络后重试"); })
      .then(function () { btn.disabled = false; btn.textContent = "提交"; });
  };

  /* ---- 举报弹窗 ---- */
  window.dkOpenReport = function () { var m = $("dkReport"); if (m) m.classList.add("on"); };
  window.dkCloseReport = function () { var m = $("dkReport"); if (m) m.classList.remove("on"); };
  window.dkSubmitReport = function (btn) {
    var m = $("dkReport");
    var type = m.querySelector('input[name="rtype"]:checked');
    var desc = (m.querySelector('textarea[name="content"]') || {}).value || "";
    var contact = (m.querySelector('input[name="contact"]') || {}).value || "";
    var box = m.querySelector(".dk-modal-box");
    if (!type) { dkErrBar(box, "请选择问题类型"); return; }
    if (!desc.trim()) { dkErrBar(box, "请填写问题描述"); return; }
    /* 联系方式选填；填了则必须是有效手机号或邮箱 */
    var ct = contact.trim();
    if (ct !== "" && !(/^1[3-9]\d{9}$/.test(ct)) && !(/^[\w.+-]+@[\w-]+\.[\w.-]+$/.test(ct))) {
      dkErrBar(box, "联系方式格式不正确（应为 11 位手机号或邮箱）");
      return;
    }
    btn.disabled = true; btn.textContent = "提交中…";
    post("/complaint.php", { site_id: m.dataset.site || 0, type: type.value, content: desc.trim(), contact: ct }).then(function (j) {
      if (j.id) { try { var ids = JSON.parse(localStorage.getItem("dk_fb") || "[]"); ids.unshift(j.id); localStorage.setItem("dk_fb", JSON.stringify(ids.slice(0, 20))); } catch (e) {} }
      // 成功提示显示在举报弹窗内；点「好的」或 9 秒后自动关闭弹窗并清空表单
      dkResPanel(box, "提交成功，感谢您的反馈", function () {
        dkCloseReport();
        var ta = m.querySelector('textarea[name="content"]'); if (ta) ta.value = "";
        var ci = m.querySelector('input[name="contact"]'); if (ci) ci.value = "";
        m.querySelectorAll('input[name="rtype"]').forEach(function (r) { r.checked = false; });
      }, 9000);
      btn.disabled = false; btn.textContent = "提交";
    }).catch(function () { dkErrBar(box, "提交失败，请稍后重试"); btn.disabled = false; btn.textContent = "提交"; });
  };

  /* ---- 我的反馈 ---- */
  window.dkOpenFeedback = function () {
    var m = $("dkFeedback"); if (!m) return;
    m.classList.add("on");
    var box = $("dkFbList");
    box.innerHTML = "加载中…";
    var ids = []; try { ids = JSON.parse(localStorage.getItem("dk_fb") || "[]"); } catch (e) {}
    if (!ids.length) { box.innerHTML = '<div class="dk-muted">暂无反馈记录</div>'; return; }
    fetch(BASE + "/complaint.php?ids=" + ids.join(",")).then(function (r) { return r.json(); }).then(function (j) {
      var list = (j && j.list) || [];
      if (!list.length) { box.innerHTML = '<div class="dk-muted">暂无反馈记录</div>'; return; }
      box.innerHTML = list.map(function (x) {
        var t = x.type ? '<div style="margin-top:6px"><span class="dk-muted">问题类型：</span>' + x.type + '</div>' : '';
        return '<div class="dk-fb-item"><div style="display:flex;justify-content:space-between"><b>' + (x.created_at || "") + '</b><span style="color:' + (x.status == 1 ? "#16a34a" : "#f59e0b") + '">' + (x.status == 1 ? "已处理" : "处理中") + "</span></div>" + t + "<div style='margin-top:6px'>" + (x.content || "") + "</div></div>";
      }).join("");
    }).catch(function () { box.innerHTML = '<div class="dk-muted">加载失败</div>'; });
  };
  window.dkCloseFeedback = function () { var m = $("dkFeedback"); if (m) m.classList.remove("on"); };
})();

/* ===== v2026.09.29：站内链接一律新标签页打开 =====
   需求：主页访问新闻/文章/栏目等页面时默认新标签页打开，不在原网页加载。
   规则：① href 为空或 # 锚点不处理（避免 JS 按钮点出空白标签）；
        ② 语言切换按钮（.dk-lang）保持当前页切换；
        ③ 已有 target 的不覆盖（友链等本就 _blank）；
        ④ 外部域名链接不处理。 */
(function () {
  function dkOpenNewTab() {
    var links = document.querySelectorAll("a[href]");
    for (var i = 0; i < links.length; i++) {
      var a = links[i];
      var h = a.getAttribute("href") || "";
      if (h === "" || h.charAt(0) === "#") continue;
      if (a.classList.contains("dk-lang")) continue;
      if (a.target) continue;
      if (/^https?:\/\//i.test(h) && h.indexOf(location.hostname) === -1) continue;
      a.target = "_blank";
    }
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", dkOpenNewTab);
  else dkOpenNewTab();
})();
