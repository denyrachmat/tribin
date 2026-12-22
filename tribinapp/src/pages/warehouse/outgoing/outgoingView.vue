<template>
  <div class="q-pa-md">
    <div class="row q-pb-md">
      <div class="col">
        <span class="text-h4">Outgoing</span>
      </div>
      <div class="col text-right">
        <q-btn icon="add" color="blue" @click="onClickNew([])">
          <q-tooltip>Create New Delivery</q-tooltip>
        </q-btn>
      </div>
    </div>

    <q-separator />

    <div class="row q-pt-md">
      <div class="col">
        <q-table
          title="Outgoing List"
          :rows="rows"
          :columns="columns"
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
              :options="columns"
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
              @keyup.enter="getOutgoingData()"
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
                <template v-if="col.name === 'TDLVORD_SLOC' && !col.value">
                  <span class="text-grey-5">—</span>
                  <q-tooltip>Dokumen ini tidak punya SO</q-tooltip>
                </template>
                <template v-else>{{ col.value }}</template>
              </q-td>
              <q-td auto-width>
                <q-btn
                  flat
                  color="orange"
                  icon="edit"
                  @click="onClickNew(props.row)"
                  dense
                >
                  <q-tooltip>Edit Data</q-tooltip>
                </q-btn>
                <q-btn
                  flat
                  color="red"
                  icon="delete"
                  @click="onDelete(props.row.TDLVORD_DLVCD)"
                  dense
                >
                  <q-tooltip>Delete</q-tooltip>
                </q-btn>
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

import outgoingCreate from "./outgoingCreate.vue";
import familyDeletePick from "./familyDeletePick.vue";

const $q = useQuasar();

const rows = ref([]);
const columns = ref([
  {
    name: "TDLVORD_DLVCD",
    label: "Delivery Order",
    field: "TDLVORD_DLVCD",
    sortable: true,
    align: "left",
  },
  {
    name: "TDLVORD_SLOC",
    label: "SO No",
    field: "TDLVORD_SLOC",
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
    label: "Customer Name",
    field: "MCUS_CUSNM",
    sortable: true,
    align: "left",
  },
  {
    name: "TDLVORD_ISSUDT",
    label: "Issue Date",
    field: "TDLVORD_ISSUDT",
    sortable: true,
    align: "left",
  },
  {
    name: "TDLVORD_REMARK",
    label: "Remark",
    field: "TDLVORD_REMARK",
    sortable: true,
    align: "left",
  },
  {
    // A row stands for a whole document, so the contents have to be readable
    // here -- otherwise the warehouse sees "qty 4" and cannot tell three
    // gensets from three gensets plus a meal allowance.
    name: "itemSummary",
    label: "Item",
    field: "itemSummary",
    sortable: false,
    align: "left",
  },
]);
const loading = ref(false);
const filterCol = ref("");
const filter = ref("");

onMounted(() => {
  getOutgoingData();
});

const getOutgoingData = async () => {
  loading.value = true;
  await api_web
    .post(`delivery/searchAPI`, {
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

const getOutgoingDataDetail = async (id) => {
  loading.value = true;
  return await api_web
    .get(`delivery/getDetailAPI/${id}`)
    .then((response) => {
      loading.value = false;
      return response.data;
    })
    .catch((e) => {
      loading.value = false;
      return null;
    });
};

const onClickNew = async (data = []) => {
  if (Object.values(data).length > 0) {
    data.listItems = await getOutgoingDataDetail(data.TDLVORD_DLVCD);
  }
  
  $q.dialog({
    component: outgoingCreate,
    componentProps: {
      dataHeader: data,
    },
    // persistent: true,
  }).onOk(async (val) => {
    getOutgoingData();
  });
};

const onDelete = async (id) => {
  // Ask which SO/SJ of the family goes, never "are you sure" for the whole
  // family: a child delete used to take the parent and every sibling with it.
  loading.value = true;
  let family;
  try {
    family = (await api_web.get(`delivery/family-docs/${btoa(id)}`)).data;
  } finally {
    loading.value = false;
  }

  const rows = family.data || [];
  const deletable = rows.filter((r) => r.can_delete);
  if (deletable.length === 0) {
    $q.notify({
      color: "negative",
      message: `Tidak ada dokumen di ${id} yang bisa dihapus.`,
    });
    return;
  }

  const docs = await new Promise((resolve) => {
    $q.dialog({
      component: familyDeletePick,
      componentProps: { rows, docNo: id },
    })
      .onOk((val) => resolve(val))
      .onCancel(() => resolve(null))
      .onDismiss(() => resolve(null));
  });

  if (!docs || docs.length === 0) return;

  const banks = rows
    .filter((r) => docs.includes(r.TDLVORD_DLVCD) && (r.banks || []).length)
    .map((r) => `${r.TDLVORD_DLVCD} terdaftar ke rekening ${r.banks.join(", ")}.`);
  if (banks.length) {
    const go = await new Promise((resolve) => {
      $q.dialog({
        title: "Konfirmasi Rekening",
        message: `${banks.join(" ")} Tetap hapus?`,
        cancel: true,
        persistent: true,
      })
        .onOk(() => resolve(true))
        .onCancel(() => resolve(false));
    });
    if (!go) return;
  }

  loading.value = true;
  try {
    const res = await api_web.delete(`delivery/${btoa(id)}`, {
      data: { docs },
    });
    $q.notify({
      color: "positive",
      message: `Terhapus: ${(res.data.deleted || []).join(", ")}`,
    });
  } finally {
    loading.value = false;
    getOutgoingData();
  }
};
</script>
