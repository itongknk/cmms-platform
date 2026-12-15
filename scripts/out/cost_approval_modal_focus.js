// Render #woCostApprovalBox inside openWorkOrderModal BEFORE attachment early return
function renderCostApprovalBox(data) {
  const box = document.getElementById("woCostApprovalBox");
  if (!box) return;
  const d = data || {};
  const canApprove = Boolean(d.can_approve_cost);
  const rawCost = Number(d.total_cost || 0);
  const costText = rawCost > 0 ? rawCost.toLocaleString("th-TH", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + " บาท" : "-";
  const approvalStatus = String(d.cost_approval_status || "").trim();
  const approvalNote = String(d.cost_approval_note || "").trim();

  const badge = document.getElementById("woCostApprovalBadge");
  const summary = document.getElementById("woCostApprovalSummary");
  const noteWrap = document.getElementById("woCostApprovalLastNoteWrap");
  const noteEl = document.getElementById("woCostApprovalLastNote");
  const form = document.getElementById("woCostApprovalForm");
  const woIdInput = document.getElementById("woCostApprovalWoId");
  const decInput = document.getElementById("woCostApprovalDecision");

  if (!canApprove && rawCost <= 0 && !approvalStatus) {
    box.classList.add("d-none");
    return;
  }

  box.classList.remove("d-none");
  if (summary) summary.textContent = "ยอดค่าใช้จ่าย: " + costText;

  if (badge) {
    if (approvalStatus === "approved") {
      badge.className = "badge text-bg-success";
      badge.textContent = "อนุมัติค่าใช้จ่ายแล้ว";
    } else if (approvalStatus === "revision_requested") {
      badge.className = "badge text-bg-warning";
      badge.textContent = "ขอทบทวนค่าใช้จ่าย";
    } else if (rawCost > 0) {
      badge.className = "badge text-bg-info";
      badge.textContent = "รอพิจารณาค่าใช้จ่าย";
    } else {
      badge.className = "badge text-bg-secondary";
      badge.textContent = "-";
    }
  }

  if (noteWrap && noteEl) {
    if (approvalNote) {
      noteEl.textContent = approvalNote;
      noteWrap.classList.remove("d-none");
    } else {
      noteEl.textContent = "";
      noteWrap.classList.add("d-none");
    }
  }

  const statusLower = String(d.status || "").toLowerCase();
  const isClosedOrCancelled = statusLower === "closed" || statusLower === "cancelled";
  if (form) {
    if (canApprove && rawCost > 0 && !isClosedOrCancelled) {
      form.classList.remove("d-none");
      if (woIdInput) woIdInput.value = String(d.id || "");
      if (decInput) decInput.value = "";
    } else {
      form.classList.add("d-none");
      if (woIdInput) woIdInput.value = "";
    }
  }
}

// Open #woDetailModal from ?wo_id= even when outside current table page/filter
document.addEventListener("DOMContentLoaded", function () {
  const params = new URLSearchParams(window.location.search);
  const focusWoId = (params.get("wo_id") || "").trim();
  const focusApproval = params.get("focus_approval") === "1";
  if (!focusWoId || typeof openWorkOrderModal !== "function") return;

  const triggerBtn = Array.from(document.querySelectorAll("[onclick*=\"openWorkOrderModal\"]")).find(function (el) {
    const raw = el.getAttribute("onclick") || "";
    return raw.includes(focusWoId);
  });

  if (triggerBtn) {
    triggerBtn.click();
  } else if (typeof window.woDetailFallbackPayloads === "object" && window.woDetailFallbackPayloads && window.woDetailFallbackPayloads[focusWoId]) {
    openWorkOrderModal(window.woDetailFallbackPayloads[focusWoId]);
    const modalEl = document.getElementById("woDetailModal");
    if (modalEl && window.bootstrap && window.bootstrap.Modal) {
      window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
  }

  if (focusApproval) {
    setTimeout(function () {
      const box = document.getElementById("woCostApprovalBox");
      if (box) {
        box.classList.remove("d-none");
        box.scrollIntoView({ behavior: "smooth", block: "center" });
      }
    }, 250);
  }
});
