<template>
  <div class="q-pa-md">
    <div class="row">
      <div class="col">
        <q-table
          :title="pageTitle"
          :rows="rows"
          :columns="columns"
          row-key="name"
          :loading="loading"
          dense
          v-model:pagination="pagination"
          class="my-sticky-header-column-table"
          @request="onRequest"
        >
          <template v-slot:top-right>
            <q-select
              outlined
              v-model="filterCol"
              :options="[...columns, { name: 'TDLVORDDETA_ITMCD', label: 'Item Name' }]"
              label="Search Columns"
              option-value="name"
              option-label="label"
              emit-value
              dense
              map-options
            />
            <q-input
              borderless
              dense
              v-model="filter"
              placeholder="Search"
              outlined
              @update:model-value="getConfirmedData(pagination)"
              debounce="1000"
            >
              <template v-slot:append>
                <q-icon name="search" />
              </template>
            </q-input>
          </template>

          <!-- For header -->
          <template v-slot:header="props">
            <q-tr :props="props">
              <q-th v-for="col in props.cols" :key="col.name" :props="props">
                {{ col.label }}
              </q-th>
              <q-th auto-width>Action</q-th>
            </q-tr>
          </template>

          <!-- For Body -->
          <template v-slot:body="props">
            <q-tr :props="props">
              <q-td v-for="col in props.cols" :key="col.name" :props="props">
                {{ col.value }}
                <!-- t_e50f23bf -- how many periods (child DOs) hang under this
                     base number. One period = no badge, as before. -->
                <q-badge
                  v-if="col.name === 'TSLO_SLOCD' && props.row.periods && props.row.periods.length > 1"
                  color="teal"
                  class="q-ml-sm"
                >
                  {{ props.row.periods.length }}
                </q-badge>
              </q-td>
              <q-td auto-width>
                <q-btn
                  v-if="allow('updateSJ')"
                  flat
                  :color="'red'"
                  icon="list"
                  dense
                  @click="updateSuratJalan(props.row)"
                  :loading="props.loading"
                >
                  <q-tooltip>Update Surat Jalan</q-tooltip>
                </q-btn>
                {{ props.row.TDLVORD_TYPE }}
                <q-btn
                  v-if="allow('gensetHarian')"
                  flat
                  :color="
                    condButton('gensetharian', props.row) || props.loading
                      ? 'grey'
                      : 'purple'
                  "
                  icon="print"
                  dense
                  @click="printDailyGenset(props.row.TDLVORD_DLVCD)"
                  :disable="
                    condButton('gensetharian', props.row) || props.loading
                  "
                  :loading="props.loading"
                >
                  <q-badge
                    v-if="props.row.PRINTCNT_GSH"
                    color="red"
                    floating
                  >
                    {{ props.row.PRINTCNT_GSH }}
                  </q-badge>
                  <q-tooltip>Print Form Genset Harian</q-tooltip>
                </q-btn>
                <q-btn
                  v-if="allow('invoice')"
                  flat
                  :color="
                    condButton('invoice', props.row) || props.loading
                      ? 'grey'
                      : 'green'
                  "
                  icon="print"
                  dense
                  @click="printInvoice(props.row)"
                  :disable="condButton('invoice', props.row) || props.loading"
                  :loading="props.loading"
                >
                  <q-badge
                    v-if="props.row.PRINTCNT_INV"
                    color="red"
                    floating
                  >
                    {{ props.row.PRINTCNT_INV }}
                  </q-badge>
                  <q-tooltip>Print Invoice</q-tooltip>
                </q-btn>
                <q-btn
                  v-if="allow('receipt')"
                  flat
                  :color="
                    condButton('receipt', props.row) || props.loading
                      ? 'grey'
                      : 'indigo'
                  "
                  icon="print"
                  dense
                  @click="printKwitansi(props.row)"
                  :disable="condButton('receipt', props.row) || props.loading"
                  :loading="props.loading"
                >
                  <q-badge
                    v-if="props.row.PRINTCNT_RCT"
                    color="red"
                    floating
                  >
                    {{ props.row.PRINTCNT_RCT }}
                  </q-badge>
                  <q-tooltip>Print Receipt</q-tooltip>
                </q-btn>
                <q-btn
                  v-if="allow('sj')"
                  flat
                  :color="
                    condButton('sj', props.row) || props.loading
                      ? 'grey'
                      : 'orange'
                  "
                  icon="print"
                  dense
                  @click="onClickPrintSJ(props.row)"
                  :disable="condButton('sj', props.row) || props.loading"
                  :loading="props.loading"
                >
                  <q-badge
                    v-if="props.row.PRINTCNT_SJ"
                    color="red"
                    floating
                  >
                    {{ props.row.PRINTCNT_SJ }}
                  </q-badge>
                  <q-tooltip>Print Surat Jalan</q-tooltip>
                </q-btn>
                <q-btn
                  v-if="allow('updateSJ')"
                  flat
                  :color="props.loading ? 'grey' : 'red'"
                  icon="delete"
                  dense
                  @click="onCancelInvoice(props.row.TDLVORD_DLVCD)"
                  :disable="props.loading"
                  :loading="props.loading"
                >
                  <q-tooltip>Print Surat Jalan</q-tooltip>
                </q-btn>
              </q-td>
            </q-tr>
          </template>

          <template v-slot:loading>
            <q-inner-loading showing color="primary" />
          </template>
        </q-table>
      </div>
    </div>
  </div>
</template>
<script setup>
import { onMounted, ref, computed } from "vue";
import { useRoute } from "vue-router";
import { api, api_web } from "boot/axios";
import { useQuasar } from "quasar";

import updateSJ from "./updateSJ.vue";

const $q = useQuasar();
const route = useRoute();

// Route may carry `invoice/:title/:datas` (base64 JSON: {"btlList":[...]}) to
// limit which action buttons are shown. See menu URLs BCCA / BCCE.
const pageTitle = computed(() => route.params.title || "Invoice List");
const btl = computed(() => {
  const raw = route.params.datas;
  if (raw == null || raw === "") return {};
  const str = Array.isArray(raw) ? raw.join("/") : String(raw);
  let decoded;
  try {
    decoded = decodeURIComponent(str);
  } catch {
    decoded = str;
  }
  try {
    return JSON.parse(atob(decoded));
  } catch {
    return {};
  }
});
// true when the payload does not restrict buttons, or lists this key
const allow = (key) => !btl.value.btlList || btl.value.btlList.includes(key);

const rows = ref([]);
const columns = ref([
  {
    name: "TDLVORD_DLVCD",
    label: "DO Number",
    field: "TDLVORD_DLVCD",
    sortable: true,
    align: "left",
  },
  {
    name: "TDLVORD_ISSUDT",
    label: "DO Date",
    field: "TDLVORD_ISSUDT",
    sortable: true,
    align: "left",
  },  
  {
    name: "TSLO_QUOCD",
    label: "Quotation",
    field: "TSLO_QUOCD",
    sortable: true,
    align: "left",
  },
  {
    name: "TSLO_SLOCD",
    label: "Sales Order",
    field: "TSLO_SLOCD",
    sortable: true,
    align: "left",
  },
  {
    name: "TDLVORD_CONDGRP",
    label: "Condition Code",
    field: "TDLVORD_CONDGRP",
    sortable: true,
    align: "left",
  },
  {
    name: "TDLVORD_INVCD",
    label: "Invoice No",
    field: "TDLVORD_INVCD",
    sortable: true,
    align: "left",
  },
  {
    name: "MCUS_CUSNM",
    label: "Customer",
    field: "MCUS_CUSNM",
    sortable: true,
    align: "left",
  },
  {
    name: "DLV_TYPE_DESC",
    label: "Type",
    field: "DLV_TYPE_DESC",
    sortable: true,
    align: "left",
  },
  // TDLVORD_INVCD
]);
const loading = ref(false);
const filterCol = ref("");
const filter = ref("");
const pagination = ref({
  rowsPerPage: 20,
  page: 1,
  rowsNumber: 20,
  sortBy: "TDLVORD_ISSUDT",
  descending: true,
});

onMounted(() => {
  getConfirmedData(pagination.value);
});

const condButton = (btn, data) => {
  // IF true then disable button
  if (btn === "gensetharian") {
    return (
      !data.dlvsj || data.dlvsj.length === 0 ||
      !data.TDLVORD_CONDGRP ||
      !data.TDLVORD_CONDGRP.toLowerCase().includes("genset")
    );
  }

  if (btn === "invoice") {
    return data.TDLVORD_TYPE === 3 || ((data.TDLVORD_TYPE !== 4 && data.TDLVORD_TYPE !== 5) && data.dlvsj.length === 0);
  }

  if (btn === "receipt") {
    return data.TDLVORD_TYPE === 3 || ((data.TDLVORD_TYPE !== 4 && data.TDLVORD_TYPE !== 5) && data.dlvsj.length === 0);
  }

  if (btn === "sj") {
    return data.TDLVORD_TYPE !== 4 && data.TDLVORD_TYPE !== 5 && data.dlvsj.length === 0;
  }
};

const onRequest = (props) => {
  console.log(props);
  getConfirmedData(props.pagination);
};

const getConfirmedData = async (paginate = {}) => {
  loading.value = true;
  await api_web
    .post("invoices/searchUpdate", {
      searchBy: filterCol.value,
      searchValue: filter.value,
      pagination: paginate,
    })
    .then((response) => {
      loading.value = false;
      rows.value = response.data.data;
      pagination.value.rowsNumber = response.data.total;
      pagination.value.page = response.data.current_page;
      pagination.value.rowsPerPage = response.data.per_page;
      pagination.value.sortBy = paginate.sortBy;
      pagination.value.descending = paginate.descending;
    })
    .catch((e) => {
      loading.value = false;
    });
};

// t_e50f23bf -- a base DO with more than one period (= more than one child DO)
// must ask WHICH period to print, because each child carries its own invoice
// number and its own amount. A single-period doc keeps the old one-click path.
// cb menerima OBJEK periode, bukan satu nomor: pada Split SJ nomor untuk
// invoice (dlvcd, satu anak) berbeda dari nomor untuk Surat Jalan (sj_doc,
// nomor dasar yang mencetak semua anaknya sekaligus).
const pickPeriod = (row, cb) => {
  const periods = row.periods || [];
  if (periods.length <= 1) {
    cb(
      periods.length === 1
        ? periods[0]
        : { dlvcd: row.TDLVORD_DLVCD, sj_doc: row.TDLVORD_DLVCD }
    );
    return;
  }

  const label = (p) =>
    `${p.slocd || p.dlvcd}` +
    (p.period_fr
      ? ` (${String(p.period_fr).slice(0, 10)} - ${String(p.period_to).slice(0, 10)})`
      : "") +
    ` · ${p.invcd || p.dlvcd}` +
    (p.n_dlvcd > 1 ? ` · ${p.n_dlvcd} SJ` : "");

  $q.dialog({
    title: "Choose Period",
    message: "This document has more than one rental period. Which one to print?",
    options: {
      type: "radio",
      model: 0,
      items: periods.map((p, i) => ({ label: label(p), value: i })),
    },
    cancel: true,
    persistent: true,
  }).onOk((i) => cb(periods[i]));
};

const printInvoice = async (val) => {
  pickPeriod(val, (p) => printInvoiceDoc(val, p.dlvcd));
};

const printInvoiceDoc = async (row, doc) => {
  loading.value = true;
  const pdfWindow = window.open("about:blank");
  await api_web
    .post("invoices/printInvoice", { ...row, TDLVORD_DLVCD: doc })
    .then((response) => {
      loading.value = false;
      // ponytail: window.open after await loses the click gesture -> popup blocked
      // -> null.document throws -> blank page. Open first, navigate after.
      const raw = atob(response.data);
      const bytes = new Uint8Array(raw.length);
      for (let i = 0; i < raw.length; i++) bytes[i] = raw.charCodeAt(i);
      const url = URL.createObjectURL(new Blob([bytes], { type: "application/pdf" }));
      if (pdfWindow) pdfWindow.location.href = url;
      else $q.notify({ type: "negative", message: "Popup diblokir. Izinkan popup lalu cetak ulang." });
    })
    .catch((e) => {
      loading.value = false;
    });
};

const printKwitansi = async (row) => {
  pickPeriod(row, (p) => printKwitansiDoc(p.dlvcd));
};

const printKwitansiDoc = async (val) => {
  loading.value = true;
  const pdfWindow = window.open("about:blank");
  await api_web
    .get(`invoices/printKwitansi/${btoa(val)}`)
    .then((response) => {
      loading.value = false;
      // ponytail: window.open after await loses the click gesture -> popup blocked
      // -> null.document throws -> blank page. Open first, navigate after.
      const raw = atob(response.data);
      const bytes = new Uint8Array(raw.length);
      for (let i = 0; i < raw.length; i++) bytes[i] = raw.charCodeAt(i);
      const url = URL.createObjectURL(new Blob([bytes], { type: "application/pdf" }));
      if (pdfWindow) pdfWindow.location.href = url;
      else $q.notify({ type: "negative", message: "Popup diblokir. Izinkan popup lalu cetak ulang." });
    })
    .catch((e) => {
      loading.value = false;
    });
};

const printSJ = async (doc) => {
  loading.value = true;
  const pdfWindow = window.open("about:blank");
  await api_web
    .get(`invoices/printSJ/${btoa(doc)}`)
    .then((response) => {
      loading.value = false;
      // ponytail: window.open after await loses the click gesture -> popup blocked
      // -> null.document throws -> blank page. Open first, navigate after.
      const raw = atob(response.data);
      const bytes = new Uint8Array(raw.length);
      for (let i = 0; i < raw.length; i++) bytes[i] = raw.charCodeAt(i);
      const url = URL.createObjectURL(new Blob([bytes], { type: "application/pdf" }));
      if (pdfWindow) pdfWindow.location.href = url;
      else $q.notify({ type: "negative", message: "Popup diblokir. Izinkan popup lalu cetak ulang." });
    })
    .catch((e) => {
      loading.value = false;
    });
};

const onClickPrintSJ = (row) => {
  const spk = row.spk;
  // Split SJ: SATU baris periode, tapi SJ tetap keluar terpisah per anak.
  // printSJ(nomor dasar) sudah meloop seluruh anaknya di backend.
  const proceed = () => pickPeriod(row, (p) => printSJ(p.sj_doc || p.dlvcd));

  if (!spk || spk.length === 0) {
    $q.dialog({
      title: "Confirmation",
      message: `SPK Not updated yet, are you sure want to print Surat Jalan ?`,
      cancel: true,
      persistent: true,
    }).onOk(proceed);
  } else {
    proceed();
  }
};

const updateSuratJalan = (val) => {
  $q.dialog({
    component: updateSJ,
    componentProps: {
      idDlv: val.TDLVORD_DLVCD,
      dataSJDB: val.dlvsj,
      payment: val.payment,
      condition: val.condition,
    },
    // persistent: true,
  }).onOk(async (val) => {
    getConfirmedData(pagination.value);
  });
};

const printDailyGenset = async (val) => {
  loading.value = true;
  const pdfWindow = window.open("about:blank");
  await api_web
    .get(`invoices/printGensetHarian/${btoa(val)}`)
    .then((response) => {
      loading.value = false;
      // ponytail: window.open after await loses the click gesture -> popup blocked
      // -> null.document throws -> blank page. Open first, navigate after.
      const raw = atob(response.data);
      const bytes = new Uint8Array(raw.length);
      for (let i = 0; i < raw.length; i++) bytes[i] = raw.charCodeAt(i);
      const url = URL.createObjectURL(new Blob([bytes], { type: "application/pdf" }));
      if (pdfWindow) pdfWindow.location.href = url;
      else $q.notify({ type: "negative", message: "Popup diblokir. Izinkan popup lalu cetak ulang." });
    })
    .catch((e) => {
      loading.value = false;
    });
};

const onCancelInvoice = (val) => {
  $q.dialog({
    title: "Confirmation",
    message: `Are you sure want to cancel this invoice ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    // Call your API to cancel the invoice here
    loading.value = true;
    api_web.delete(`invoices/${btoa(val)}`).then((response) => {
      loading.value = false;
      $q.notify({
        type: "positive",
        message: "Invoice cancelled successfully",
      });
      getConfirmedData(pagination.value);
      loading.value = false;
    });
  });
};
</script>
