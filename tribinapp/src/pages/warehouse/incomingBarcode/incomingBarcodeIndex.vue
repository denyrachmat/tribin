<template>
  <div class="q-pa-md">
    <div class="row q-pb-md">
      <div class="col">
        <span class="text-h4">Incoming Barcode</span>
      </div>
      <div class="col text-right">
        <q-btn icon="add" color="blue" @click="onClickNew()">
          <q-tooltip>Create Barcode</q-tooltip>
        </q-btn>
      </div>
    </div>

    <q-separator />

    <div class="row q-pt-md">
      <div class="col">
        <q-table
          title="Barcoded Incoming List"
          :rows="rows"
          :columns="cols"
          row-key="TRCVBC_BCCD"
          :loading="loading"
          dense
          :pagination="{
            rowsPerPage: 20,
          }"
          class="my-sticky-header-column-table"
        >
          <template v-slot:top-right>
            <q-select
              outlined
              v-model="filterCol"
              :options="cols"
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
              @update:model-value="getIncomingData()"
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
              <q-th auto-width>Action</q-th>
              <q-th v-for="col in props.cols" :key="col.name" :props="props">
                {{ col.label }}
              </q-th>
            </q-tr>
          </template>

          <!-- For Body -->
          <template v-slot:body="props">
            <q-tr :props="props">
              <q-td auto-width>
                <q-btn
                  flat
                  :color="'red'"
                  icon="delete"
                  @click="onDelete(props.row.TRCVBC_BCCD)"
                  dense
                  :disable="props.row.det && props.row.det.length === 0"
                >
                  <q-tooltip>{{
                    props.row.det && props.row.det.length === 0
                      ? "All qty already confirmed"
                      : "Cancel Barcode"
                  }}</q-tooltip>
                </q-btn>
                <q-btn
                  flat
                  :color="'indigo'"
                  icon="print"
                  @click="onPrint([props.row])"
                  dense
                  :disable="props.row.det && props.row.det.length === 0"
                >
                  <q-tooltip>Print Barcode</q-tooltip>
                </q-btn>
              </q-td>
              <q-td v-for="col in props.cols" :key="col.name" :props="props">
                <span
                  :class="
                    col.name === 'STOCK_QTY' && Number(props.row.STOCK_QTY ?? 0) <= 0
                      ? 'text-red'
                      : ''
                  "
                >
                  {{ col.value }}
                </span>
              </q-td>
            </q-tr>
          </template>
        </q-table>
      </div>
    </div>
  </div>
</template>
<script setup>
import { onMounted, ref } from "vue";
import { api, api_web } from "boot/axios";
import { useQuasar } from "quasar";
import { printLabel, RAW_QUEUE } from "boot/qz";

import barcodeCreate from "./barcodeCreate.vue";
import sourcePoolPicker from "./sourcePoolPicker.vue";

const $q = useQuasar();

const rows = ref([]);
const cols = ref([
  {
    name: "TRCVBC_BCCD",
    label: "Barcode ID",
    field: "TRCVBC_BCCD",
    sortable: true,
    align: "left",
  },
  {
    name: "TRCV_RCVCD",
    label: "Doc No",
    field: "TRCV_RCVCD",
    sortable: true,
    align: "left",
  },
  {
    name: "MSUP_SUPNM",
    label: "Supplier",
    field: "MSUP_SUPNM",
    sortable: true,
    align: "left",
  },
  {
    name: "item_code",
    label: "Item Code",
    field: "item_code",
    sortable: true,
    align: "left",
  },
  {
    name: "MITM_ITMNM",
    label: "Item Name",
    field: "MITM_ITMNM",
    sortable: true,
    align: "left",
  },
  {
    name: "TRCVBC_BCQT",
    label: "Qty",
    field: "TRCVBC_BCQT",
    sortable: true,
    align: "right",
    format: (val) => `${val.toLocaleString()}`,
  },
  {
    name: "STOCK_QTY",
    label: "Sisa Stok",
    field: "STOCK_QTY",
    sortable: true,
    align: "right",
    format: (val) => Number(val ?? 0).toLocaleString(),
  },
]);

const loading = ref(false);
const filterCol = ref("");
const filter = ref("");

onMounted(() => {
  getIncomingData();
});

const getIncomingData = async () => {
  loading.value = true;
  await api_web
    .post(`receiveBarcodes/searchAPI`, {
      searchBy: filterCol.value,
      searchValue: filter.value,
    })
    .then((response) => {
      loading.value = false;
      rows.value = response.data.data;
    })
    .catch((e) => {
      loading.value = false;
    });
};

const onPrint = (datanya) => {
  $q.dialog({
    title: "Confirmation",
    message: `Are you sure want to print this barcode ? Input copy print you wanted.`,
    cancel: true,
    persistent: true,
    prompt: {
      model: 1,
      type: "number", // optional
    },
  }).onOk(async (copies) => {
    try {
      await printLabels(datanya, copies);
    } catch (e) {
      notifyPrintError(e);
    }
  });
};

const notifyPrintError = (e) => {
  $q.notify({
    type: "negative",
    message: `Print gagal: ${e?.message || e}`,
    timeout: 8000,
  });
};

// One label per barcode code, `copies` times each; the QZ session stays open.
// The item name comes from the row's own MITM_ITMNM column, never a substitute.
const printLabels = async (listData, copies = 1) => {
  const rows = (listData || []).filter((val) => val && val.TRCVBC_BCCD);

  if (!rows.length) {
    throw new Error("Tidak ada barcode untuk dicetak");
  }

  const missing = rows.filter((val) => !String(val.MITM_ITMNM || "").trim());
  if (missing.length) {
    throw new Error(
      `Nama item kosong untuk barcode ${missing
        .map((val) => val.TRCVBC_BCCD)
        .join(", ")}`
    );
  }

  const count = Math.max(1, parseInt(copies, 10) || 1);

  for (const val of rows) {
    await printLabel({
      payload: val.TRCVBC_BCCD,
      itemName: val.MITM_ITMNM,
      copies: count,
    });
  }

  $q.notify({
    message: `${rows.length * count} label terkirim ke ${RAW_QUEUE}`,
    color: "green",
    timeout: 5000,
  });
};

const onDelete = (id) => {
  $q.dialog({
    title: "Confirmation",
    message: `Are you sure want to delete this barcode ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    loading.value = true;
    await api_web.delete(`receiveBarcode/${id}`).then((response) => {
      loading.value = false;
      getIncomingData();
    });
  });
};

// The + button no longer opens a context-free create dialog. A barcode labels
// stock that already exists, so the operator must first pick the source pool
// the label belongs to. Order is enforced here: picker -> create.
const onClickNew = () => {
  $q.dialog({
    component: sourcePoolPicker,
  }).onOk((pool) => {
    if (!pool) return;
    openCreate(pool);
  });
};

const openCreate = (pool) => {
  $q.dialog({
    component: barcodeCreate,
    componentProps: {
      source_docno: pool.source_docno,
      source_form: pool.source_form,
      item_code: pool.item_code,
      item_name: pool.item_name,
      location: pool.location,
      max_qty: pool.available_qty,
    },
    // persistent: true,
  }).onOk(async (result) => {
    if (result && result.stale) {
      // Pool changed between picking and submitting. No reservation, no retry:
      // the operator selects again from a freshly fetched pool list.
      onClickNew();
      return;
    }
    getIncomingData();
  });
};

// const onConfirmation = (data = []) => {
//   $q.dialog({
//     component: incomingConfirmDet,
//     componentProps: {
//       dataHeader: data,
//     },
//     // persistent: true,
//   }).onOk(async (val) => {
//     getOutgoingData();
//   });
// }
</script>
