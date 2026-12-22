<template>
  <div class="q-pa-md">
    <div class="row q-pb-md">
      <div class="col">
        <span class="text-h4">Incoming</span>
      </div>
      <div class="col text-right">
        <q-btn icon="add" color="blue" @click="onClickNew()">
          <q-tooltip>Create New Incoming</q-tooltip>
        </q-btn>
      </div>
    </div>

    <q-separator />

    <div class="row q-pt-md">
      <div class="col">
        <q-table
          title="Updated Incoming List"
          :rows="rows"
          :columns="cols"
          row-key="TDLVORD_DLVCD"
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
              :options="col"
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
              @update:model-value="getOutgoingData()"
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
                  :color="
                    parseInt(props.row.CONFIRMED_QTY) == props.row.TOT_RCV
                      ? 'grey'
                      : 'orange'
                  "
                  icon="edit"
                  @click="onClickNew(props.row)"
                  dense
                  :disable="
                    parseInt(props.row.CONFIRMED_QTY) == props.row.TOT_RCV
                  "
                >
                  <q-tooltip>{{
                    parseInt(props.row.CONFIRMED_QTY) == props.row.TOT_RCV
                      ? "All qty already confirmed"
                      : "Edit Data"
                  }}</q-tooltip>
                </q-btn>
                <q-btn
                  flat
                  :color="
                    parseInt(props.row.CONFIRMED_QTY) == props.row.TOT_RCV
                      ? 'grey'
                      : 'red'
                  "
                  icon="delete"
                  @click="onDelete(props.row.id)"
                  dense
                  :disable="
                    parseInt(props.row.CONFIRMED_QTY) == props.row.TOT_RCV
                  "
                >
                  <q-tooltip>{{
                    parseInt(props.row.CONFIRMED_QTY) == props.row.TOT_RCV
                      ? "All qty already confirmed"
                      : "Delete Data"
                  }}</q-tooltip>
                </q-btn>
                <q-btn
                  flat
                  :color="
                    parseInt(props.row.CONFIRMED_QTY) == props.row.TOT_RCV
                      ? 'grey'
                      : 'indigo'
                  "
                  icon="check"
                  @click="onConfirmation(props.row)"
                  dense
                  :disable="
                    parseInt(props.row.CONFIRMED_QTY) == props.row.TOT_RCV
                  "
                >
                  <q-tooltip>{{
                    parseInt(props.row.CONFIRMED_QTY) == props.row.TOT_RCV
                      ? "All qty already confirmed"
                      : "Confirm Data"
                  }}</q-tooltip>
                </q-btn>
                <!-- <q-btn
                  flat
                  :color="bcLen(props.row) == 0 ? 'grey' : 'indigo'"
                  icon="print"
                  @click="onPrintBarcode(props.row.bc)"
                  dense
                  :disable="bcLen(props.row) == 0"
                >
                  <q-tooltip>{{
                    bcLen(props.row) == 0
                      ? "No Barcode has been created, please confirm first!"
                      : "Barcode Print"
                  }}</q-tooltip>
                </q-btn> -->
                <q-btn
                  flat
                  :color="bcLen(props.row) == 0 || props.row.RCV_STATE == 1 ? 'grey' : 'indigo'"
                  icon="print"
                  @click="onPrintSJAmbil(props.row.TRCV_REFFNO)"
                  dense
                  :disable="bcLen(props.row) == 0 || props.row.RCV_STATE == 1"
                >
                  <q-tooltip>{{
                    bcLen(props.row) == 0
                      ? "Cannot print, please confirm first!"
                      : "Print Surat jalan ambil"
                  }}</q-tooltip>
                </q-btn>
                <q-btn
                  flat
                  color="indigo"
                  icon="picture_as_pdf"
                  @click="onPrintDebitOrder(props.row.id)"
                  dense
                >
                  <q-tooltip>Print Debit Order</q-tooltip>
                </q-btn>
                <q-btn
                  flat
                  :color="bcLen(props.row) == 0 ? 'grey' : 'green'"
                  icon="print"
                  @click="onPrintBarcode(props.row.bc)"
                  dense
                  :disable="bcLen(props.row) == 0"
                >
                  <q-tooltip>{{
                    bcLen(props.row) == 0
                      ? "No Barcode has been created, please confirm first!"
                      : "Print Barcode"
                  }}</q-tooltip>
                </q-btn>
              </q-td>
              <q-td v-for="col in props.cols" :key="col.name" :props="props">
                {{ col.value }}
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

import incomingCreate from "./incomingCreate.vue";
import incomingConfirmDet from "./incomingConfirmDet.vue";

const $q = useQuasar();

// bc is a lazy relation: an ADJ/STK header or a row with no barcode returns
// null/undefined here, and (null).length threw inside the row render.
const bcLen = (row) => row.bc?.length ?? 0;

const rows = ref([]);
const cols = ref([
  {
    name: "TRCV_RCVCD",
    label: "Receive ID",
    field: "TRCV_RCVCD",
    sortable: true,
    align: "left",
  },
  {
    name: "TRCV_REFFNO",
    label: "Reff. No",
    field: "TRCV_REFFNO",
    sortable: true,
    align: "left",
  },
  {
    name: "RCV_STATE",
    label: "Type",
    field: "RCV_STATE",
    sortable: true,
    align: "left",
    format: (val) => {
      if (val == 1) return "PO Receive";
      else if (val == 2) return "Return Sales";
      else return "Unknown";
    },
  },
  {
    name: "MSUP_SUPNM",
    label: "Supplier Name",
    field: "MSUP_SUPNM",
    sortable: true,
    align: "left",
  },
  {
    name: "TOT_RCV",
    label: "Total Qty",
    field: "TOT_RCV",
    sortable: true,
    align: "left",
    format: (val) => `${(val ?? 0).toLocaleString()}`,
  },
  {
    name: "MSUP_CURCD",
    label: "Currency",
    field: "MSUP_CURCD",
    sortable: true,
    align: "left",
  },
  {
    name: "TOT_AMT",
    label: "Total Amount",
    field: "TOT_AMT",
    sortable: true,
    align: "left",
    format: (val) => `${(val ?? 0).toLocaleString()}`,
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
    .post(`receive/searchAPI`, {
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

const onClickNew = (data = []) => {
  $q.dialog({
    component: incomingCreate,
    componentProps: {
      dataHeader: data,
    },
    // persistent: true,
  }).onOk(async (val) => {
    getIncomingData();
  });
};

const onConfirmation = (data = []) => {
  $q.dialog({
    component: incomingConfirmDet,
    componentProps: {
      dataHeader: data,
    },
    // persistent: true,
  }).onOk(async (val) => {
    getIncomingData();
  });
};

const onDelete = (data) => {
  $q.dialog({
    title: "Confirmation",
    message: `Are you sure want to delete this DO ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    loading.value = true;
    await api_web.delete(`receive/item/${data}`).then((res) => {
      loading.value = false;
      getIncomingData();
    });
  })
};

const onPrintBarcode = (data) => {
  $q.dialog({
    title: "Confirmation",
    message: `Are you sure want to print all of this DO barcode ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    loading.value = true;
    try {
      await printLabels(data);
    } catch (e) {
      notifyPrintError(e);
    } finally {
      loading.value = false;
    }
  });
};

const onPrintSJAmbil = async (val) => {
  loading.value = true;
  await api_web
    .get(`invoices/printSJ/${btoa(val)}/inc`)
    .then((response) => {
      loading.value = false;
      let pdfWindow = window.open("");
      pdfWindow.document.write(
        "<iframe width='100%' height='100%' src='data:application/pdf;base64, " +
          encodeURI(response.data) +
          "'></iframe>"
      );
    })
    .catch((e) => {
      loading.value = false;
      notifyPrintError(e);
    });
}

const onPrintDebitOrder = async (id) => {
  loading.value = true;
  await api_web
    .get(`receive/debitOrder/${btoa(String(id))}`, { responseType: "blob" })
    .then((response) => {
      loading.value = false;
      const url = URL.createObjectURL(
        new Blob([response.data], { type: "application/pdf" })
      );
      window.open(url, "_blank");
    })
    .catch((e) => {
      loading.value = false;
      notifyPrintError(e);
    });
};

// The print endpoints reject with a plain {message} body (e.g. a Surat Jalan Ambil
// whose receipt has no date); surface that text, not axios' "Request failed".
const notifyPrintError = (e) => {
  $q.notify({
    type: "negative",
    message: `Print gagal: ${
      e?.response?.data?.message || e?.message || e
    }`,
    timeout: 8000,
  });
};

// One label per barcode code; each print reuses the open QZ session.
// The item name comes from the row's own MITM_ITMNM column, never a substitute.
const printLabels = async (listData) => {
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

  for (const val of rows) {
    await printLabel({ payload: val.TRCVBC_BCCD, itemName: val.MITM_ITMNM });
  }

  $q.notify({
    message: `${rows.length} label terkirim ke ${RAW_QUEUE}`,
    color: "green",
    timeout: 5000,
  });
};

const onExportBarcode = (bc) => {
  $q.dialog({
    title: "Confirmation",
    message: `Do you want to export all this item ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    loading.value = true;
    await api_web
      .post(`receive/exportExcel`, {
        bc: bc
      }, {
        responseType: 'arraybuffer'
      })
      .then((datas) => {
        loading.value = false;
        const link = document.createElement("a");
        link.download = name;
        // const data = await fetch(datas).then((res) => res.blob());
        link.href = window.URL.createObjectURL(
          new Blob([datas.data], { type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" })
        );
        link.click();
        link.remove();
        window.URL.revokeObjectURL(link.href);
      });
  });
}
</script>
