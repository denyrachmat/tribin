<template>
  <q-dialog
    ref="dialogRef"
    @hide="onDialogHide"
    transition-show="slide-up"
    transition-hide="slide-down"
    full-width
    persistent
  >
    <q-card class="q-dialog-plugin bg-white q-pa-sm">
      <q-card-section>
        <div class="text-h6">
          {{
            props.preview ? "Preview " : props.quoHeader ? "Edit " : "Create "
          }}
          Quotation
        </div>
      </q-card-section>

      <!-- Preview-only: the condition group picked at create time. Sits outside
           the inert section so the list can still be opened read-only. -->
      <q-card-section v-if="props.preview" class="q-pa-sm">
        <div class="row items-center">
          <div class="col">
            <q-item-label caption>Conditions Group</q-item-label>
            <div class="text-subtitle1">{{ quotationGroupConditionsName }}</div>
          </div>
          <div class="col-auto">
            <q-btn
              flat
              icon="visibility"
              color="indigo"
              label="View Conditions"
              @click="onClickViewListConditions"
            >
              <q-badge color="red" floating>{{
                quotationConditions.length
              }}</q-badge>
            </q-btn>
          </div>
        </div>
      </q-card-section>

      <!-- inert while previewing: blocks click, focus and typing for the whole
           form subtree (stronger than per-control :disable), so a preview can
           never change a field nor reach the save path. -->
      <q-card-section class="q-pa-sm" :inert="props.preview">
        <fieldset style="border: 1px black solid; border-radius: 10px">
          <legend style="margin-left: 1em; padding: 0.2em 0.8em">
            <b>Header</b>
          </legend>

          <div class="row">
            <div class="col">
              <q-input
                label="Quotation Code"
                dense
                filled
                v-model="quotationCode"
                disable
                :loading="loading"
              />
            </div>
            <div class="col q-pl-md">
              <q-input
                filled
                v-model="quotationIssueDate"
                dense
                label="Issue Date"
                :loading="loading"
                @click="quotationIssueDate.qDateProxy.show()"
                mask="####-##-##"
                fill-mask
                hint="Mask: YYYY-MM-DD"
              >
                <template v-slot:append>
                  <q-icon name="event" class="cursor-pointer">
                    <q-popup-proxy
                      cover
                      transition-show="scale"
                      transition-hide="scale"
                    >
                      <q-date v-model="quotationIssueDate" mask="YYYY-MM-DD">
                        <div class="row items-center justify-end">
                          <q-btn
                            v-close-popup
                            label="Close"
                            color="primary"
                            flat
                          />
                        </div>
                      </q-date>
                    </q-popup-proxy>
                  </q-icon>
                </template>
              </q-input>
            </div>
          </div>
          <div class="row">
            <div class="col">
              <q-select
                dense
                filled
                label="Customer Name"
                v-model="quotationCustomerCode"
                use-input
                input-debounce="500"
                :options="listCustomers"
                @filter="
                  (val, update, abort) => filterFn(val, update, abort, 'cust')
                "
                behavior="dialog"
                option-label="MCUS_CUSNM"
                option-value="MCUS_CUSCD"
                emit-value
                map-options
                :loading="loading"
                :readonly="quotationType === 3"
                :disable="quotationCode !== ''"
              />
            </div>
            <div class="col q-pl-md">
              <q-input
                label="Attn."
                dense
                filled
                v-model="quotationAttn"
                :loading="loading"
              />
            </div>
          </div>
          <div class="row q-pt-md">
            <div class="col">
              <q-input
                label="Subject"
                dense
                filled
                v-model="quotationSubject"
                :loading="loading"
                :readonly="quotationType === 3"
              />
            </div>
            <div class="col q-pl-md">
              <q-input
                label="Project Location"
                dense
                filled
                v-model="quotationProjectLocation"
                :loading="loading"
              />
            </div>
          </div>
        </fieldset>

        <div class="q-pa-sm">
          <q-btn-toggle
            v-model="quotationType"
            spread
            class="my-custom-toggle"
            no-caps
            rounded
            unelevated
            toggle-color="primary"
            color="white"
            text-color="primary"
            :options="[
              { label: 'Rental', value: 1 },
              { label: 'Sale', value: 2 },
              { label: 'Service', value: 3 },
            ]"
            dense
            @update:model-value="(value) => onChangeType(value)"
            :loading="loading"
          />
        </div>

        <div class="q-pb-md" v-if="quotationType === 3">
          <q-select
            dense
            filled
            label="Service ID"
            v-model="chooseServiceID"
            :options="listServiceID"
            behavior="dialog"
            option-label="LBLDATA"
            option-value="SRVH_DOCNO"
            emit-value
            map-options
            :loading="loading"
            @update:model-value="(value) => onChooseService(value)"
            @click="dataSrv()"
          >
          </q-select>
        </div>

        <div class="q-pb-md" v-if="quotationType === 2 || quotationType === 3">
          <q-input
            prefix="Rp"
            label="Service & Transportation Price"
            v-model="quotationServPrice"
            filled
            dense
            :loading="loading"
          />
        </div>

        <fieldset
          style="
            border: 1px black solid;
            border-radius: 10px;
            height: 35vh;
            overflow: auto;
          "
        >
          <legend style="margin-left: 1em; padding: 0.2em 0.8em">
            <b>Detail Items</b>
          </legend>
          <div class="row q-pb-md">
            <div class="col">
              <q-btn
                flat
                icon="add"
                color="blue"
                label="Add Lines"
                @click="onAddItemLine"
                :disable="!quotationType"
                :loading="loading"
              >
              </q-btn>
              <q-btn
                color="red"
                @click="onClearLines"
                flat
                icon="refresh"
                :loading="loading"
              >
                <q-tooltip>Clear All Lines</q-tooltip>
              </q-btn>
            </div>
            <div class="col text-right">
              <q-btn
                color="blue"
                label="Assign Conditions"
                @click="onClickConditions"
                :loading="loading"
              >
              </q-btn>
              <q-btn
                color="indigo"
                label="Assign Bank Account"
                @click="onClickChooseBankAcc"
                :loading="loading"
              >
                <q-badge color="red" floating>{{ payment.length }}</q-badge>
              </q-btn>
              <q-btn
                icon="visibility"
                color="indigo"
                flat
                @click="onClickViewListConditions"
                :loading="loading"
              >
                <q-tooltip>View Conditions</q-tooltip>
                <q-badge color="red" floating>{{
                  quotationConditions.length
                }}</q-badge>
              </q-btn>
            </div>
          </div>
          <div class="row">
            <div class="col">
              <q-list bordered dense>
                <template v-if="listSavedItems.length > 0">
                  <q-item
                    v-for="(items, idx) in listSavedItems"
                    :key="idx"
                    class="q-my-sm"
                    dense
                  >
                    <q-item-section avatar>
                      <q-avatar text-color="blue">
                        {{ idx + 1 }}
                      </q-avatar>
                    </q-item-section>
                    <q-item-section>
                      <q-item-label>
                        <q-select
                          dense
                          filled
                          label="Item Name"
                          v-model="items.item"
                          use-input
                          input-debounce="500"
                          :options="listItems"
                          @filter="
                            (val, update, abort) =>
                              filterFn(val, update, abort, 'item')
                          "
                          behavior="dialog"
                          option-label="MITM_ITMNM"
                          option-value="MITM_ITMNM"
                          emit-value
                          map-options
                          :loading="loading"
                          @update:model-value="(val) => { onSelectItem(val, idx); resolveLineDiscount(idx); }"
                        >
                        </q-select>
                      </q-item-label>
                    </q-item-section>
                    <q-item-section
                      v-if="quotationType === 1 || quotationType === 2"
                    >
                      <q-item-label>
                        <q-select
                          dense
                          filled
                          label="Usage"
                          v-model="items.usage"
                          use-input
                          input-debounce="500"
                          :options="listUsage"
                          @filter="
                            (val, update, abort) =>
                              filterFn(val, update, abort, 'usage')
                          "
                          behavior="dialog"
                          option-label="MUSAGE_DESCALL"
                          option-value="id"
                          emit-value
                          map-options
                          :loading="loading"
                        />
                      </q-item-label>
                    </q-item-section>
                    <q-item-section>
                      <q-item-label>
                        <q-input
                          prefix="Rp"
                          dense
                          label="Price"
                          filled
                          v-model="items.price"
                          :loading="loading"
                          @update:model-value="() => onLineNumbersChanged(idx)"
                        >
                          <template v-slot:append>
                            <q-btn
                              round
                              dense
                              flat
                              icon="search"
                              @click="onClickSearchPrice(items.item, idx)"
                            >
                              <q-tooltip>Search Price</q-tooltip>
                            </q-btn>
                          </template>
                        </q-input>
                      </q-item-label>
                    </q-item-section>
                    <q-item-section>
                      <q-item-label>
                        <q-input dense label="Qty" filled v-model="items.qty" :loading="loading" @update:model-value="() => onLineNumbersChanged(idx)" />
                      </q-item-label>
                    </q-item-section>
                    <q-item-section>
                      <q-item-label>
                        <q-input
                          prefix="Rp"
                          dense
                          label="Discount"
                          filled
                          :model-value="items.discount.input"
                          :loading="items.discount.loading"
                          :error="!!items.discount.error"
                          :error-message="items.discount.error"
                          @update:model-value="(val) => onDiscountInput(val, idx)"
                          @blur="() => onDiscountBlur(idx)"
                        />
                        <div class="row items-center q-gutter-xs q-pt-xs">
                          <q-badge :color="discView(items.discount).color" :text-color="discView(items.discount).textColor">
                            {{ discView(items.discount).label }}
                            <q-tooltip>{{ discView(items.discount).hint }}</q-tooltip>
                          </q-badge>
                          <span class="text-caption">Net: Rp {{ fmt(lineNet(items)) }}</span>
                          <q-btn
                            round
                            dense
                            flat
                            icon="receipt_long"
                            :disable="!hasParts(items.discount)"
                            @click="onToggleParts(idx)"
                          >
                            <q-tooltip>Parts breakdown (what the engine offered)</q-tooltip>
                          </q-btn>
                          <q-btn
                            round
                            dense
                            flat
                            icon="block"
                            color="grey"
                            @click="onClearDiscount(idx)"
                          >
                            <q-tooltip>Clear the discount on this line (saves an explicit 0)</q-tooltip>
                          </q-btn>
                          <q-btn
                            round
                            dense
                            flat
                            icon="undo"
                            :disable="items.discount.state === DISC_STATE.RESOLVED"
                            @click="onRevertDiscount(idx)"
                          >
                            <q-tooltip>Revert to the resolved discount</q-tooltip>
                          </q-btn>
                        </div>
                        <div v-if="partsOpen[idx] && shownParts(items.discount).length">
                          <div
                            v-for="(p, pIdx) in shownParts(items.discount)"
                            :key="pIdx"
                            class="text-caption"
                          >
                            {{ p.code }} ({{ p.src }}/{{ p.type }} {{ p.value }}) : Rp {{ fmt(p.amount) }}
                          </div>
                        </div>
                      </q-item-label>
                    </q-item-section>
                    <q-item-section
                      v-if="quotationType === 1 || quotationType === 2"
                    >
                      <q-item-label>
                        <q-input
                          dense
                          label="Electricity"
                          filled
                          v-model="items.electric"
                        />
                      </q-item-label>
                    </q-item-section>
                    <!-- <q-item-section v-if="quotationType === 2">
                      <q-item-label>
                        <q-input dense label="Qty" filled v-model="items.qty" />
                      </q-item-label>
                    </q-item-section> -->

                    <q-item-section side>
                      <q-btn
                        icon="delete"
                        color="red"
                        flat
                        @click="onClickDeleteLines(idx)"
                      />
                    </q-item-section>
                  </q-item>
                </template>
                <q-item class="q-my-sm" clickable v-ripple v-else>
                  <q-item-section>
                    <q-item-label> No Items Added </q-item-label>
                  </q-item-section>
                </q-item>
              </q-list>
            </div>
          </div>
        </fieldset>
      </q-card-section>

      <q-card-actions align="right">
        <template v-if="props.preview">
          <q-btn flat label="Close" color="primary" @click="onDialogCancel" />
        </template>
        <template v-else>
          <q-btn
            label="OK"
            color="primary"
            @click="onSubmitData()"
            :disable="stateSubmit"
            :loading="loading"
          />
          <q-btn flat label="Cancel" color="red" @click="onDialogCancel" />
        </template>
      </q-card-actions>
    </q-card>
  </q-dialog>
</template>
<script setup>
import { ref, onMounted, computed } from "vue";
import { useQuasar, useDialogPluginComponent } from "quasar";
import { api, api_web } from "boot/axios";

import { masterDataStore } from "stores/masterDataStore";

import assignConditionsView from "pages/master/conditions/assignConditionsView.vue";
import viewAssignedCond from "pages/master/conditions/viewAssignedCond.vue";
import quotationBankChoose from "./quotationBankChoose.vue";
import priceManageIndex from "src/pages/master/price/priceManageIndex.vue";
import priceChooser from "src/pages/master/price/priceChooser.vue";

import {
  DISC_STATE,
  applyResolved,
  clearDiscount,
  createLineDiscount,
  discStateView,
  fromStoredRow,
  isInvalid,
  markError,
  markLoading,
  netOf,
  onBlur,
  partsToShow,
  hasPartsToShow,
  payloadFor,
  revertToResolved,
  round2,
  setOverride,
} from "./lineDiscount.mjs";

const $q = useQuasar();

const store = masterDataStore();

const props = defineProps({
  quoHeader: String,
  preview: Boolean,
});

onMounted(async () => {
  if (store.getCustomer.length === 0) {
    await getCustomer("");
    store.setCustomer(listCustomers.value);
  } else {
    listCustomers.value = store.getCustomer;
  }

  if (store.getItem.length === 0) {
    await getItem("");
    store.setItem(listItems.value);
  } else {
    listItems.value = store.getItem;
  }

  if (store.getUsage.length === 0) {
    await getUsage("");
    store.setUsage(listUsage.value);
  } else {
    listUsage.value = store.getUsage;
  }

  if (props.quoHeader) {
    await getSavedData(props.quoHeader);
  }

  if (props.preview) {
    await getCondGroupList();
  }

  dataSrv();
});

const loading = ref(false);
const quotationCode = ref("");
const quotationIssueDate = ref("");
const quotationCustomerCode = ref("");
const quotationAttn = ref("");
const quotationSubject = ref("");
const quotationProjectLocation = ref("");
const quotationGroupConditions = ref("");
const quotationConditions = ref([]);
// Preview only: the stored TQUOCOND_GROUP holds the group name; resolve the
// live MCONDITION_RPT_STAT from the existing group endpoint so a renamed group
// still shows its current name, falling back to the stored value.
const condGroupList = ref([]);
const quotationGroupConditionsName = computed(() => {
  if (!quotationGroupConditions.value) return "-";
  const hit = condGroupList.value.find(
    (row) =>
      row.MCONDITION_RPT_STAT === quotationGroupConditions.value ||
      row.MCOND_GRPNM === quotationGroupConditions.value
  );
  return hit ? hit.MCONDITION_RPT_STAT : quotationGroupConditions.value;
});
const quotationType = ref(1);
const quotationServPrice = ref(0);
const payment = ref([]);
const listSavedItems = ref([]);
const partsOpen = ref({});

// ---- per-line discount state (lineDiscount.mjs owns the transitions) --------
const discView = (d) => discStateView(d);
const shownParts = (d) => partsToShow(d);
const hasParts = (d) => hasPartsToShow(d);
const fmt = (n) => String(Number(n || 0));
const lineNet = (line) => netOf(line.discount, line.price, line.qty);
const onToggleParts = (idx) => {
  partsOpen.value[idx] = !partsOpen.value[idx];
};
const onDiscountInput = (val, idx) => {
  const line = listSavedItems.value[idx];
  const gross = round2((Number(line.price) || 0) * (Number(line.qty) || 0));
  listSavedItems.value[idx] = { ...line, discount: setOverride(line.discount, val, gross) };
};
const onDiscountBlur = (idx) => {
  const line = listSavedItems.value[idx];
  listSavedItems.value[idx] = { ...line, discount: onBlur(line.discount) };
};
const onClearDiscount = (idx) => {
  const line = listSavedItems.value[idx];
  listSavedItems.value[idx] = { ...line, discount: clearDiscount(line.discount) };
};
const onRevertDiscount = (idx) => {
  const line = listSavedItems.value[idx];
  listSavedItems.value[idx] = { ...line, discount: revertToResolved(line.discount) };
};
// Resolve one line's discount from the engine and adopt the figure. Each call
// carries a reqId so a slow answer for a previous item cannot overwrite the
// current line.
const resolveLineDiscount = async (idx) => {
  const line = listSavedItems.value[idx];
  if (!line || !line.item) return;
  const gross = round2((Number(line.price) || 0) * (Number(line.qty) || 0));
  const reqId = (line.discount.reqId || 0) + 1;
  listSavedItems.value[idx] = { ...line, discount: markLoading(line.discount, true, reqId) };
  await api_web
    .post("discount/preview-line", {
      MCUS_CUSCD: quotationCustomerCode.value,
      MITM_ITMCD: line.item,
      gross,
    })
    .then((response) => {
      const cur = listSavedItems.value[idx];
      if (!cur || cur.discount.reqId !== reqId) return;
      listSavedItems.value[idx] = {
        ...cur,
        discount: applyResolved(cur.discount, {
          amount: response.data.discount,
          parts: response.data.parts,
          gross,
          source: "engine",
        }),
      };
    })
    .catch((e) => {
      const cur = listSavedItems.value[idx];
      if (!cur || cur.discount.reqId !== reqId) return;
      listSavedItems.value[idx] = { ...cur, discount: markError(cur.discount, "Discount preview failed.") };
    });
};
const onLineNumbersChanged = (idx) => {
  const line = listSavedItems.value[idx];
  // The stored snapshot is shown as-is; only a fresh (non-stored) line
  // re-resolves when its numbers change underneath it.
  if (line && line.discount && line.discount.source !== "stored") {
    resolveLineDiscount(idx);
  }
};

const chooseServiceID = ref("");
const listServiceID = ref("");

const listItems = ref([]);
const listCustomers = ref([]);
const listUsage = ref([]);

const stateSubmit = computed(
  () =>
    quotationType.value === 1
      ? listSavedItems.value.length === 0 ||
        listSavedItems.value.filter((fil) => !fil.item || !fil.price).length > 0
      : listSavedItems.value.length === 0 ||
        listSavedItems.value.filter(
          (fil) => !fil.item || !fil.price || !fil.qty
        ).length > 0
  // || !quotationServPrice.value
);

// Select Customer
const filterFn = (val, update, abort, fun) => {
  update(async () => {
    if (fun === "cust") {
      await getCustomer(val);
    }

    if (fun === "item") {
      await getItem(val);
    }

    if (fun === "usage") {
      await getUsage(val);
    }
  });
};

const getCustomer = async (val) => {
  loading.value = true;
  await api_web
    .post("customer/searchAPI", {
      searchValue: val,
    })
    .then((response) => {
      loading.value = false;
      listCustomers.value = response.data.data;
    })
    .catch(() => {
      loading.value = false;
    });
};

const getItem = async (val) => {
  loading.value = true;
  await api_web
    .post("item/searchAPI", {
      searchValue: val,
      IS_ITMCD: 0,
    })
    .then((response) => {
      loading.value = false;
      listItems.value = response.data.data;
    })
    .catch(() => {
      loading.value = false;
    });
};

const getUsage = async (val) => {
  loading.value = true;
  await api_web
    .post("usage/searchAPI", {
      searchValue: val,
    })
    .then((response) => {
      loading.value = false;
      listUsage.value = response.data.data;
    })
    .catch(() => {
      loading.value = false;
    });
};

const getSavedData = async (val) => {
  loading.value = true;
  await api
    .get(`transaction/quotation/view/${btoa(val)}`)
    .then((response) => {
      loading.value = false;

      const hasil = response.data.data;

      quotationCode.value = hasil.TQUO_QUOCD;
      quotationIssueDate.value = hasil.TQUO_ISSUDT;
      quotationCustomerCode.value = hasil.TQUO_CUSCD;
      quotationAttn.value = hasil.TQUO_ATTN;
      quotationSubject.value = hasil.TQUO_SBJCT;
      quotationProjectLocation.value = hasil.TQUO_PROJECT_LOCATION;
      quotationGroupConditions.value = hasil.cond;
      quotationConditions.value = hasil.condlist;
      quotationType.value = parseInt(hasil.TQUO_TYPE);
      quotationServPrice.value = hasil.TQUO_SERVTRANS_COST;
      payment.value = hasil.payment;

      hasil.det.map((valDet) => {
        listSavedItems.value.push({
          item: valDet.TQUODETA_ITMCD,
          usage: parseInt(valDet.TQUODETA_USAGE),
          price: valDet.TQUODETA_PRC,
          electric: valDet.TQUODETA_ELECTRICITY,
          qty: valDet.TQUODETA_ITMQT,
          // The SAVED snapshot, adopted as-is and NOT re-resolved: a later
          // master-rate edit must not move a figure the customer already holds.
          // fromStoredRow keeps NULL (legacy, never computed) sourceless so the
          // backend still resolves it, and marks a real figure 'stored' so the
          // re-save re-declares it (defect t_fb555c8d).
          discount: fromStoredRow(valDet),
        });
      });
      console.log(response);
    })
    .catch(() => {
      loading.value = false;
    });
};

const onAddItemLine = () => {
  listSavedItems.value.push({
    item: "",
    usage: "",
    price: "",
    electric: "",
    qty: 1,
    discount: createLineDiscount(),
  });
};

const onClickDeleteLines = (idx) => {
  $q.dialog({
    title: "Confirmation",
    message: `Do you want to delete this lines no ${idx + 1} ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    listSavedItems.value.splice(idx, 1);
  });
};

const onClearLines = () => {
  $q.dialog({
    title: "Confirmation",
    message: `Do you want to clear all this line ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    listSavedItems.value = [];
  });
};

const onClickConditions = () => {
  $q.dialog({
    component: assignConditionsView,
    componentProps: {
      typeGroup: "quo",
    },
    // persistent: true,
  }).onOk(async (val) => {
    quotationGroupConditions.value = val.MCONDITION_RPT_STAT;
    quotationConditions.value = val.group;
  });
};

const getCondGroupList = async () => {
  await api
    .get("master/conditions/getdataGroup/quo")
    .then((response) => {
      condGroupList.value = response.data.data || [];
    })
    .catch(() => {
      condGroupList.value = [];
    });
};

const onClickViewListConditions = () => {
  $q.dialog({
    component: viewAssignedCond,
    componentProps: {
      listCond: quotationConditions.value,
    },
    // persistent: true,
  }).onOk(async (val) => {});
};

const onClickChooseBankAcc = () => {
  $q.dialog({
    component: quotationBankChoose,
    componentProps: {
      payment: payment.value,
    },
    // persistent: true,
  }).onOk(async (val) => {
    payment.value = val;
  });
};

const dataSrv = async () => {
  loading.value = true;
  await api_web
    .post("servicesAdmins/search", {
      searchBy: "TSRVD_FLGSTS",
      searchValue: "2",
      onlyShowWoQuo: true,
    })
    .then((response) => {
      loading.value = false;
      listServiceID.value = response.data.data;
    })
    .catch((e) => {
      loading.value = false;
    });
};

const onSubmitData = async () => {
  $q.dialog({
    title: "Confirmation",
    message: `Do you want to save all this data ?`,
    cancel: true,
    persistent: true,
  }).onOk(async () => {
    if (quotationConditions.value.length === 0) {
      $q.dialog({
        title: "Confirmation",
        message: `You're not selecting any condition, are you sure want to continue ?`,
        cancel: true,
        persistent: true,
      }).onOk(async () => {
        submitingData();
      });
    } else {
      submitingData();
    }
  });
};

const submitingData = async () => {
  loading.value = true;
  // An invalid figure blocks OK rather than letting the backend reject the
  // whole quotation on submit.
  const badLine = listSavedItems.value.findIndex((line) =>
    isInvalid(line.discount, line.price, line.qty)
  );
  if (badLine !== -1) {
    loading.value = false;
    $q.dialog({
      title: "Invalid discount",
      message: `Line ${badLine + 1}: ${listSavedItems.value[badLine].discount.error || "the discount exceeds the line gross."}`,
    });
    return;
  }
  await api_web
    .post("quotationNew/saveAPI", {
      TQUO_QUOCD: quotationCode.value,
      TQUO_CUSCD: quotationCustomerCode.value,
      TQUO_ATTN: quotationAttn.value,
      TQUO_SBJCT: quotationSubject.value,
      TQUO_ISSUDT: quotationIssueDate.value,
      TQUO_PROJECT_LOCATION: quotationProjectLocation.value,
      TQUO_TYPE: quotationType.value,
      TQUO_SERVTRANS_COST: quotationServPrice.value,
      // Each line sends exactly what was confirmed: absent key = the backend
      // resolves (fresh Auto), explicit discamt = override / clear / stored
      // snapshot re-declared on a re-save.
      DET: listSavedItems.value.map((line) => ({
        item: line.item,
        usage: line.usage,
        price: line.price,
        electric: line.electric,
        qty: line.qty,
        ...payloadFor(line.discount),
      })),
      COND: quotationGroupConditions.value,
      CONDLIST: quotationConditions.value,
      PAYMENT: payment.value,
    })
    .then((response) => {
      loading.value = false;
      console.log(response);
      onDialogOK();
    })
    .catch(() => {
      loading.value = false;
    });
};

const onChangeType = (value) => {
  quotationGroupConditions.value = "";
  quotationConditions.value = [];
  quotationServPrice.value = 0;
  listSavedItems.value = [];
};

const onChooseService = async (val) => {
  loading.value = true;
  await api_web
    .post("servicesAdmins/search", {
      searchBy: "SRVH_DOCNO",
      searchValue: val,
    })
    .then((response) => {
      loading.value = false;
      const getData = response.data.data[0];

      quotationCustomerCode.value = getData.MCUS_CUSCD;
      quotationSubject.value = `SERVICE - ${val}`;
      let listItems = [];
      getData.detail.map((valMap) => {
        valMap.list_fix_det.map((valMapDet) => {
          listSavedItems.value.push({
            item: valMapDet.MITM_ITMCD,
            usage: 0,
            price: valMapDet.TSRVF_PRC,
            electric: "",
            qty: valMapDet.TSRVF_QTY,
            discount: createLineDiscount(),
          });
        });
      });

      console.log(getData);
    })
    .catch((e) => {
      loading.value = false;
    });
};

const onClickSearchPrice = async (item, idx) => {
  const getUsersDet =
    document.cookie
      .split("; ")
      .find((row) => row.startsWith("user_det="))
      ?.split("=")[1] || "";
  const userDet = getUsersDet
    ? JSON.parse(decodeURIComponent(getUsersDet))
    : {};

  $q.dialog({
    component: priceChooser,
    componentProps: {
      branch: userDet ? userDet.branch : "",
      selectedItemName: item,
      searchPriceParam: {
        MITMSPRC_TYPE: quotationType.value === 1 ? "REN" : "",
      },
    },
    // persistent: true,
  }).onOk(async (val) => {
    console.log(val);
    listSavedItems.value[idx].price = val.MITMSPRC_PRC;
  });
};

const onSelectItem = (item, idx) => {
  console.log("Selected Item:", [item, idx]);
  // The picker is option-value="MITM_ITMNM" against M_ITM_GRP, so `item` is the
  // display name and saveAPI stores it verbatim in TQUODETA_ITMCD - the backend
  // resolver accepts the NAME directly. Resolving the code from it here used to
  // cost a searchAPITBL round-trip that filters with LIKE and takes data[0],
  // i.e. silently picks one sibling for a shared name ('GENSET 15 KVA' is both
  // GN-015/GENSET and PL-008/POWERLIGHTING).
  //
  // The only consumer of the resolved code is the buy-price pre-fill, whose
  // table M_ITMBPRICE is keyed by CODE (MITMBPRC_ITMCD). The dialog the "search"
  // button opens (priceChooser, IS_ITMCD=1 rows) already lists every code
  // sibling under the name, so it stays the place that disambiguates.
  const getItem = async (val) => {
    return await api_web
      .post("item/searchAPITBL", {
        searchValue: val,
        isITMCD: 1,
      })
      // data[0] of a LIKE search is ambiguous for a shared name - never take it
      // silently. Exactly one row means the name identifies one item; anything
      // else leaves the price lookup to the explicit price dialog.
      .then((response) => {
        const rows = response.data.data || [];
        if (rows.length === 1) return rows[0].MITM_ITMCD;
        if (rows.length > 1) {
          console.warn(
            "Ambiguous item name, price pre-fill skipped - pick the price explicitly:",
            val
          );
        }
        return null;
      });
  };

  const getPriceList = async () => {
    loading.value = true;
    const itemcd = await getItem(item);
    console.log("Item Code:", itemcd);

    if (!itemcd) {
      return Promise.resolve(0);
    }

    return api_web
      .post(
        "/price/search",
        itemcd
          ? {
              cg:
                document.cookie
                  .split("; ")
                  .find((row) => row.startsWith("CGID="))
                  ?.split("=")[1] || "",
              filter: {
                MITMBPRC_ITMCD: itemcd,
                MITMSPRC_TYPE: quotationType.value === 1 ? "REN" : "",
              },
            }
          : {
              cg:
                document.cookie
                  .split("; ")
                  .find((row) => row.startsWith("CGID="))
                  ?.split("=")[1] || "",
            }
      )
      .then((response) => response.data.data ? response.data.data[0].MITMSPRC_PRC : 0)
      .finally(() => {
        loading.value = false;
      });
  };

  getPriceList().then((res) => {
    listSavedItems.value[idx].price = res ?? 0;
  });
};

const { dialogRef, onDialogHide, onDialogOK, onDialogCancel } =
  useDialogPluginComponent();
</script>
