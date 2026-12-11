(() => {
  const statusLabels = {
    Pending: '待确认', Active: '已确认', Invalid: '已失效', Frozen: '已冻结',
    Hold: '待核对', Retry: '待重试',
  };
  const reasons = {
    official_payment_evidence_missing: '缺少原生付款证据',
    historical_snapshot_missing: '缺少原时返佣快照',
    payment_refund_pending: '订单退款待核对',
    native_commit_confirmation_pending: '付款提交待核对',
    accounting_write_failed: '佣金入账待重试',
    payment_identity_changed: '原生付款身份变化',
    exclusive_reward_owner_unproven: '缺少推荐归属证据',
  };

  function start() {
    const root = document.querySelector('[data-referral]');
    if (!root) return;
    const select = (key) => root.querySelector(`[data-${key}]`);
    const admin = root.dataset.referral === 'admin';
    const status = select('status');
    let page = 1;
    let pendingTransfer = null;
    let transferStore = null;

    async function api(path = '', values, params) {
      const url = '/referral-program' + path;
      const response = values === undefined ? await Axios.get(url, { params }) : await Axios.post(url, values);
      if (response.data.status === 422 && path === '/credit') throw new ReferralValidationError(response.data.msg);
      if (response.data.status !== 200) throw new Error(response.data.msg || '操作失败');
      return response.data.data;
    }

    function rows(key, entries, fields, edit) {
      const body = select(key);
      body.replaceChildren();
      for (const entry of entries) {
        const line = body.insertRow();
        for (const field of fields) {
          const value = entry[field];
          line.insertCell().textContent = field === 'status' ? statusLabels[value] || value
            : field === 'reason' ? reasons[value] || value : value;
        }
        if (edit) {
          const button = document.createElement('button');
          button.type = 'button';
          button.textContent = '编辑';
          button.addEventListener('click', () => edit(entry));
          line.insertCell().append(button);
        }
      }
      if (!entries.length) {
        const empty = body.insertRow().insertCell();
        empty.colSpan = fields.length;
        empty.textContent = '暂无记录';
      }
    }

    function fillRule(entry) {
      const form = select('rule');
      for (const field of Object.keys(entry)) {
        const input = form.elements.namedItem(field);
        if (input) input.value = entry[field];
      }
      form.elements.namedItem('product_id').focus();
    }

    function pagination(data) {
      select('page').textContent = `第 ${data.page} 页，共 ${data.total} 条`;
      select('prev').disabled = data.page <= 1;
      select('next').disabled = data.page * 25 >= data.total;
    }

    async function load() {
      const data = await api('', undefined, { page });
      if (admin) {
        select('editor').hidden = !data.can_edit;
        select('confirmation').elements.namedItem('freeze_days').value = data.freeze_days;
        rows('rules', data.rules, ['product_id', 'ratio', 'amount', 'renew_ratio', 'renew_amount'], data.can_edit ? fillRule : null);
        rows('rewards', data.rewards, ['order_id', 'client_id', 'promoter_id', 'product_id', 'buy_amount', 'awards_amount', 'refund_amount', 'status']);
        rows('holds', data.holds, ['order_id', 'status', 'reason']);
      } else {
        select('join').hidden = data.joined;
        select('account').hidden = !data.joined;
        if (!data.joined) return;
        select('link').value = new URL(data.link, window.location.origin).href;
        if (!transferStore) {
          transferStore = 'referral-credit:' + data.link;
          try {
            const outstanding = JSON.parse(sessionStorage.getItem(transferStore));
            if (outstanding) {
              pendingTransfer = outstanding;
              select('transfer').elements.namedItem('amount').value = outstanding.amount;
            }
          } catch (_) {}
        }
        const values = { invites: data.invites, pending: data.pending, available: data.available };
        for (const key of Object.keys(values)) select(key).textContent = values[key];
        rows('rewards', data.rewards, ['order_id', 'product_id', 'buy_amount', 'awards_amount', 'refund_amount', 'status']);
      }
      pagination(data);
    }

    async function action(callback, success = '') {
      status.textContent = '正在处理…';
      try {
        await callback();
        status.textContent = success;
      } catch (error) {
        status.textContent = error.data?.msg || error.message || '暂时无法完成，请重试';
      }
    }

    function submit(key, callback) {
      const form = select(key);
      form.addEventListener('submit', (event) => {
        event.preventDefault();
        const button = form.querySelector('button[type=submit]');
        button.disabled = true;
        action(async () => {
          await callback(Object.fromEntries(new FormData(form)));
          await load();
        }, '已保存').finally(() => { button.disabled = false; });
      });
    }

    if (admin) {
      submit('confirmation', (values) => api('/confirmation', values));
      submit('rule', (values) => api('/rule', values));
      submit('supplement', (values) => api('/supplement', values));
    } else {
      select('join').addEventListener('click', (event) => {
        const button = event.currentTarget;
        button.disabled = true;
        action(async () => { await api('/join', {}); await load(); }, '已开启推介计划')
          .finally(() => { button.disabled = false; });
      });
      select('copy').addEventListener('click', () => {
        const link = select('link');
        link.select();
        action(() => navigator.clipboard.writeText(link.value), '已复制邀请链接');
      });
      submit('transfer', async ({ amount }) => {
        if (pendingTransfer && pendingTransfer.amount !== amount) {
          throw new Error('上一笔请求尚未确认，请用原金额重试，避免重复转入');
        }
        if (!pendingTransfer) {
          const random = crypto.getRandomValues(new Uint8Array(16));
          const key = Array.from(random, (byte) => byte.toString(16).padStart(2, '0')).join('');
          pendingTransfer = { amount, request_key: key };
          try { sessionStorage.setItem(transferStore, JSON.stringify(pendingTransfer)); } catch (_) {}
        }
        try {
          await api('/credit', pendingTransfer);
          pendingTransfer = null;
          try { sessionStorage.removeItem(transferStore); } catch (_) {}
        } catch (error) {
          // An explicit validation failure confirms there was no transfer.
          if (error instanceof ReferralValidationError) {
            pendingTransfer = null;
            try { sessionStorage.removeItem(transferStore); } catch (_) {}
          }
          throw error;
        }
      });
    }

    select('prev').addEventListener('click', () => action(async () => { page -= 1; await load(); }));
    select('next').addEventListener('click', () => action(async () => { page += 1; await load(); }));
    action(load);
  }

  class ReferralValidationError extends Error {}
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
