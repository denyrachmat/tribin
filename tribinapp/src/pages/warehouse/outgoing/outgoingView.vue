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
                {{ col.value }}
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
                  <q-tooltip>Edit Data</q-tooltip>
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

const onDelete = (id) => {
  $q.dialog({
    title: "Confirmation",
    message: `Are you sure want to delete this data ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    loading.value = true;
    await api_web.delete(`delivery/${btoa(id)}`).then((res) => {
      loading.value = false;
      getOutgoingData();
    });
  });
};
</script>
