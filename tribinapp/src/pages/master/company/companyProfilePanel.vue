<template>
  <div class="q-pa-md">
    <div class="text-h6">Company Profile</div>
    <div class="row">
      <div class="col">
        <q-input
          v-model="forms.name"
          label="Company Name"
          dense
          filled
          :loading="loading"
        ></q-input>
      </div>
    </div>
    <div class="row q-pt-sm">
      <div class="col">
        <q-input
          v-model="forms.address"
          label="Address"
          type="textarea"
          dense
          filled
          :loading="loading"
        ></q-input>
      </div>
    </div>
    <div class="row q-pt-sm">
      <div class="col">
        <q-input
          v-model="forms.phone"
          label="Telp"
          dense
          filled
          :loading="loading"
        ></q-input>
      </div>
      <div class="col q-pl-sm">
        <q-input
          v-model="forms.fax"
          label="Fax"
          dense
          filled
          :loading="loading"
        ></q-input>
      </div>
    </div>
    <div class="row q-pt-sm">
      <div class="col">
        <q-input
          v-model="forms.letter_head"
          label="Letter Head"
          dense
          filled
          :loading="loading"
        ></q-input>
      </div>
    </div>
    <div class="row q-pt-sm" v-for="(appr, idx) in forms.approval" :key="idx">
      <div class="col">
        <fieldset style="border: 1px black solid; border-radius: 10px">
          <legend style="margin-left: 1em; padding: 0.2em 0.8em">
            <b>{{ safeCapitalize(idx) }} Approval</b>
          </legend>
          <div class="row q-pa-md">
            <div class="col text-right">
              <q-btn
                icon="add"
                color="primary"
                @click="
                  appr.push({
                    isOwnApproval: false,
                    isEmptyApproval: false,
                    isSupplierOrCustApproval: false,
                    remarks: '',
                    username: '',
                  })
                "
                outline
              />
            </div>
          </div>
          <div class="row q-col-gutter-sm q-pt-sm">
            <div class="col-12 col-md-6 col-lg-4" v-for="(quo, idxQuo) in appr" :key="idxQuo">
              <q-card flat bordered :class="`sign-card ${signTone(quo)}`">
                <q-card-section class="q-pb-none">
                  <div class="row items-center no-wrap">
                    <div class="col">
                      <q-badge color="primary" :label="`Posisi ${idxQuo + 1}`" />
                      <span class="q-ml-sm text-caption text-grey-7">{{ signRole(quo) }}</span>
                    </div>
                    <div class="col-auto">
                      <q-btn flat dense icon="chevron_left" color="primary"
                        :disable="idxQuo === 0"
                        @click="moveSign(appr, idxQuo, -1)">
                        <q-tooltip>Geser ke kiri</q-tooltip>
                      </q-btn>
                      <q-btn flat dense icon="chevron_right" color="primary"
                        :disable="idxQuo === appr.length - 1"
                        @click="moveSign(appr, idxQuo, 1)">
                        <q-tooltip>Geser ke kanan</q-tooltip>
                      </q-btn>
                      <q-btn flat dense icon="delete" color="red"
                        @click="removeSign(appr, idxQuo)">
                        <q-tooltip>Hapus</q-tooltip>
                      </q-btn>
                    </div>
                  </div>
                </q-card-section>
                <q-card-section>
              <div class="row">
                <div class="col">
                  <q-toggle
                    v-model="quo.isOwnApproval"
                    @update:model-value="val => {
                      if (val) {
                        quo.isEmptyApproval = false;
                        quo.isSupplierOrCustApproval = false;
                        quo.isOtherApproval = false;
                      }
                    }"
                    color="green"
                    label="Own Approve ?"
                  />
                  <q-toggle
                    v-model="quo.isEmptyApproval"
                    @update:model-value="val => {
                      if (val) {
                        quo.isOwnApproval = false;
                        quo.isSupplierOrCustApproval = false;
                        quo.isOtherApproval = false;
                      }
                    }"
                    color="green"
                    label="Empty Approval ?"
                  />
                  <q-toggle
                    v-model="quo.isSupplierOrCustApproval"
                    @update:model-value="val => {
                      if (val) {
                        quo.isOwnApproval = false;
                        quo.isEmptyApproval = false;
                        quo.isOtherApproval = false;
                      }
                    }"
                    color="green"
                    label="Supplier/Customer Approval ?"
                  />
                  <q-toggle
                    v-model="quo.isOtherApproval"
                    @update:model-value="val => {
                      if (val) {
                        quo.isOwnApproval = false;
                        quo.isEmptyApproval = false;
                        quo.isSupplierOrCustApproval = false;
                      }
                    }"
                    color="green"
                    label="Other Approval ?"
                  />
                </div>
              </div>
              <div class="row">
                <div class="col">
                  <q-input
                    v-model="quo.remarks"
                    label="Approval Remarks"
                    dense
                    filled
                    :loading="loading"
                  ></q-input>
                </div>
              </div>
              <div class="row q-pt-sm">
                <div class="col">
                  <q-select
                    dense
                    filled
                    :label="`Approval ${idxQuo + 1}`"
                    v-model="quo.username"
                    :options="listUsername"
                    :loading="loading"
                    emit-value
                    map-options
                    :disable="quo.isOwnApproval || quo.isEmptyApproval || quo.isSupplierOrCustApproval"
                    option-value="id"
                    option-label="name"
                    v-if="!quo.isEmptyApproval && !quo.isOwnApproval && !quo.isSupplierOrCustApproval && !quo.isOtherApproval"
                  >
                  </q-select>
                  <q-input
                    v-model="quo.username"
                    label="Approval Name"
                    dense
                    filled
                    :loading="loading"
                    v-if="quo.isOtherApproval"
                  ></q-input>
                </div>
              </div>
                </q-card-section>
              </q-card>
            </div>
          </div>
        </fieldset>
      </div>
    </div>
    <div class="row q-pt-sm">
      <div class="col text-right">
        <q-btn
          color="primary"
          label="save"
          @click="onClickSave()"
          :loading="loading"
        ></q-btn>
      </div>
    </div>
  </div>
</template>
<script setup>
import { onMounted, ref } from "vue";
import { api, api_web } from "boot/axios";
import { useQuasar } from "quasar";

const $q = useQuasar();
const forms = ref({
  id: "-",
  name: "",
  address: "",
  phone: "",
  fax: "",
  letter_head: "",
  approval: {
    quotation: [],
    proforma_invoice: [],
    invoice: [],
    receipt: [],
    sj: [],
    sj_return: [],
    marketing_report: [],
    purchase_order: [],
    purchase_history: [],
  },
});
const loading = ref(false);
const listUsername = ref([]);

onMounted(() => {
  getProfileData();
  getUsersList();
});

const moveSign = (arr, idx, dir) => {
  const to = idx + dir;
  if (to < 0 || to >= arr.length) return;
  const [moved] = arr.splice(idx, 1);
  arr.splice(to, 0, moved);
};

const removeSign = (arr, idx) => arr.splice(idx, 1);

// what this row prints as, so the order is not guesswork
const signRole = (quo) => {
  if (quo.isOwnApproval) return "Pembuat";
  if (quo.isEmptyApproval) return "Kosong (tanpa nama)";
  if (quo.isSupplierOrCustApproval) return "Supplier / Customer";
  if (quo.isOtherApproval) return "Nama bebas";
  return "Approver";
};

const signTone = (quo) => {
  if (quo.isOwnApproval) return "tone-own";
  if (quo.isEmptyApproval) return "tone-empty";
  if (quo.isSupplierOrCustApproval) return "tone-ext";
  if (quo.isOtherApproval) return "tone-free";
  return "tone-user";
};

const approvalLabels = {
  return_supp_form: "Return Supp. Form",
};

const safeCapitalize = (str) =>
  approvalLabels[str] ||
  (str ? str.replace(/_/g, ' ').replace(/^./, c => c.toUpperCase()) : "");

const onClickSave = () => {
  $q.dialog({
    title: "Confirmation",
    message: `Are you sure want to update the profile ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    loading.value = true;
    await api_web
      .put(`company/management-form/${forms.value.id}`, {
        ...forms.value,
      })
      .then((response) => {
        loading.value = false;

        getProfileData();
      })
      .catch((e) => {
        loading.value = false;
      });
    // management-form
  });
};

const getProfileData = async () => {
  loading.value = true;
  await api_web
    .get(`company/management-form-api`)
    .then((response) => {
      loading.value = false;
      const datanya = response.data;

      console.log(forms.value);
      forms.value = { ...forms.value, ...datanya };
      console.log(forms.value);
    })
    .catch((e) => {
      loading.value = false;
    });
};

const getUsersList = async () => {
  loading.value = true;
  await api_web
    .get(`user`)
    .then((response) => {
      loading.value = false;
      listUsername.value = response.data.data;
    })
    .catch((e) => {
      loading.value = false;
    });
};
</script>

<style scoped>
.sign-card {
  border-left: 4px solid var(--q-primary);
  transition: box-shadow 0.15s ease;
}
.sign-card:hover {
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.18);
}
.sign-card.tone-own { border-left-color: #21ba45; }
.sign-card.tone-user { border-left-color: #1976d2; }
.sign-card.tone-ext { border-left-color: #f2c037; }
.sign-card.tone-free { border-left-color: #9c27b0; }
.sign-card.tone-empty { border-left-color: #bdbdbd; }
</style>
