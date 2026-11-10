<template>
  <template v-for="(form, idx) in listForms" :key="idx">
    <fieldset
      style="border: 1px black solid; border-radius: 10px"
      v-if="form.types === 'title'"
      class="full-width q-pa-md"
    >
      <legend style="margin-left: 1em; padding: 0.2em 0.8em">
        <b>{{ form.name }}</b>
      </legend>

      <div class="row q-col-gutter-md q-pa-md" v-if="form.children">
        <dynamicForms :forms="form.children" v-model="valueForm" />
      </div>
    </fieldset>

    <div :class="`col-${form.formLength}`">
      <q-input
        v-if="form.types && form.types.includes('input')"
        :label="form.name"
        v-model="
          valueForm[
            form.name
              .toLowerCase()
              .replace(/[^a-z0-9]+/g, '_')
              .replace(/^_|_$/g, '')
          ]
        "
        outlined
        dense
        :type="form.types && form.types.includes('int') ? 'number' : 'text'"
        :readonly="form.types === 'inputDate' || form.types === 'inputDateTime'"
      >
        <template
          v-slot:prepend
          v-if="form.types === 'inputDate' || form.types === 'inputDateTime'"
        >
          <q-icon name="event" class="cursor-pointer">
            <q-popup-proxy
              cover
              transition-show="scale"
              transition-hide="scale"
            >
              <q-date
                v-model="
                  valueForm[
                    form.name
                      .toLowerCase()
                      .replace(/[^a-z0-9]+/g, '_')
                      .replace(/^_|_$/g, '')
                  ]
                "
                mask="YYYY-MM-DD HH:mm"
              >
                <div class="row items-center justify-end">
                  <q-btn v-close-popup label="Close" color="primary" flat />
                </div>
              </q-date>
            </q-popup-proxy>
          </q-icon>
        </template>

        <template
          v-slot:append
          v-if="form.types === 'inputTime' || form.types === 'inputDateTime'"
        >
          <q-icon name="access_time" class="cursor-pointer">
            <q-popup-proxy
              cover
              transition-show="scale"
              transition-hide="scale"
            >
              <q-time
                v-model="
                  valueForm[
                    form.name
                      .toLowerCase()
                      .replace(/[^a-z0-9]+/g, '_')
                      .replace(/^_|_$/g, '')
                  ]
                "
                mask="YYYY-MM-DD HH:mm"
                format24h
              >
                <div class="row items-center justify-end">
                  <q-btn v-close-popup label="Close" color="primary" flat />
                </div>
              </q-time>
            </q-popup-proxy>
          </q-icon>
        </template>
      </q-input>
      <q-select
        v-if="form.types === 'select'"
        :label="form.name"
        :options="form.options"
        v-model="
          valueForm[
            form.name
              .toLowerCase()
              .replace(/[^a-z0-9]+/g, '_')
              .replace(/^_|_$/g, '')
          ]
        "
        emit-value
        map-options
        outlined
        dense
      />
      <q-select
        v-if="form.types === 'selectAPI'"
        :label="form.name"
        @filter="
          (inputValue, doneFn, abortFn) =>
            filterFn(inputValue, doneFn, abortFn, form)
        "
        :options="form.options"
        v-model="
          valueForm[
            form.name
              .toLowerCase()
              .replace(/[^a-z0-9]+/g, '_')
              .replace(/^_|_$/g, '')
          ]
        "
        emit-value
        map-options
        :multiple="form.apiOpt?.multiple ?? false"
        outlined
        dense
        use-input
      >
        <template v-slot:no-option>
          <q-item>
            <q-item-section class="text-grey"> No results </q-item-section>
          </q-item>
        </template>
      </q-select>
      <q-select
        v-if="form.types === 'selectMultiple'"
        :label="form.name"
        :options="form.options"
        v-model="
          valueForm[
            form.name
              .toLowerCase()
              .replace(/[^a-z0-9]+/g, '_')
              .replace(/^_|_$/g, '')
          ]
        "
        emit-value
        map-options
        multiple
        outlined
        dense
      />
    </div>
  </template>
</template>
<script setup>
import { ref, computed, onMounted, watch } from "vue";
import { useQuasar } from "quasar";
import dynamicForms from "./dynamicForms.vue";
import { api, api_web } from "boot/axios";

const props = defineProps({
  forms: Array,
  modelValue: Object,
});

const $q = useQuasar();
const valueForm = ref(props.modelValue ?? {});
const loadingAPI = ref(false);
const listForms = ref([]);

const emit = defineEmits(["update:modelValue"]);

onMounted(() => {
  listForms.value = props.forms;
  valueForm.value = props.forms.reduce((acc, form) => {
    const formKey = form.name
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, "_")
      .replace(/^_|_$/g, "");
    if (form.types && form.types.includes("selectMultiple")) {
      acc[formKey] = [];
    } else if (form.types && form.types.includes("integer")) {
      acc[formKey] = 0;
    } else if(form.types && form.types.includes("selectAPI")) {
      acc[formKey] = "";
      if (props.modelValue && props.modelValue[formKey]) {
        // prefill selectAPI options if modelValue has a value for it
        getDataforSelectAPI(form.apiOpt).then((data) => {
          const matchedOption = data.find(
            (option) => option.id === props.modelValue[formKey]
          );
          if (matchedOption) {
            valueForm.value[formKey] = matchedOption.id;
          }
        });
      }
    } else {
      acc[formKey] = "";
    }
    return acc;
  }, {});

  if (props.modelValue) {
    valueForm.value = props.modelValue;
  }
});

const snakeKey = (name) =>
  String(name ?? "")
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, "_")
    .replace(/^_|_$/g, "");

// Forms arrive as a tree (GENCODE parent/children), so the form a descriptor
// points at must be searched recursively.
const findFormById = (list, id) => {
  for (const f of list || []) {
    if (f.id === id) return f;
    const hit = findFormById(f.children, id);
    if (hit) return hit;
  }
  return null;
};

// A filter criterion may carry a nested descriptor
// {method:"id", search_by, search_value:"2252"} that must be resolved against
// the form the user actually filled in - PIC As -> 2252 -> pic_as -> "SUPIR".
// getHREmployee skips non-scalar values, so an unresolved descriptor silently
// disables the filter; resolve it to a scalar, or drop it.
const resolveDescriptor = (d) => {
  if (!d || typeof d !== "object") return "";
  if (d.method !== "id") return "";
  const target = findFormById(listForms.value, parseInt(d.search_value));
  return target ? valueForm.value[snakeKey(target.name)] ?? "" : "";
};

const getDataforSelectAPI = async (optApi, searchValue) => {
  loadingAPI.value = true;
  try {
    // GENCODE stores this url as an absolute production origin. Resolve only
    // its path against the env-scoped api_web baseURL so staging calls staging
    // (api_web baseURL comes from TRIBIN_ENV). Non-absolute urls pass through.
    const url = /^https?:\/\//i.test(optApi.url || "")
      ? new URL(optApi.url).pathname
      : optApi.url;

    // Typed search text must reach the backend as a SEPARATE scalar filter, so
    // the server narrows the pool and not only the browser. The GENCODE
    // descriptor filter is preserved verbatim - getHREmployee skips its nested
    // object value and applies full_name LIKE %typed% (an allowlisted field).
    const payload = { ...(optApi.data || {}) };

    // Resolve every descriptor-valued filter entry to a scalar, dropping the
    // ones with no selection so an empty PIC As does not send "" and collapse
    // the whole pool.
    if (payload.filter) {
      const resolved = {};
      for (const [field, criteria] of Object.entries(payload.filter)) {
        const value = criteria?.value;
        const isDescriptor =
          value && typeof value === "object" && value.method === "id";
        // Only descriptor-shaped values need resolving. A plain scalar filter
        // is already valid and must pass through, otherwise the constraint is
        // dropped silently.
        if (!isDescriptor) {
          resolved[field] = criteria;
          continue;
        }
        // Descriptor with nothing selected yet -> no constraint at all.
        const scalar = resolveDescriptor(value);
        if (scalar) resolved[field] = { ...criteria, value: scalar };
      }
      payload.filter = resolved;
    }

    const typedSearch = String(searchValue ?? "").trim();
    if (typedSearch) {
      payload.filter = {
        ...(payload.filter || {}),
        full_name: { op: "like", value: typedSearch },
      };
    }

    const response = await api_web[optApi.method](
      url,
      payload,
      optApi.headers || {}
    );

    console.log(response.data);

    return response.data.map((item) =>
      Object.keys(optApi.data).reduce((acc, key) => {
        acc[key] = item[optApi.data[key]];
        return acc;
      }, {})
    );
  } catch (error) {
    console.error("Error fetching data for select API:", error);
    return [];
  } finally {
    loadingAPI.value = false;
  }
};

const filterFn = (val, update, abort, formData) => {
  // Typed query drives a client-side substring match on the option label;
  // the GENCODE filter descriptor only narrows the pool (e.g. PIC As -> role).
  const typed = String(val ?? "")
    .trim()
    .toLowerCase();
  const labelKey = "label";

  getDataforSelectAPI(formData.apiOpt, val)
    .then((data) => {
      // console.log('data for select API', data)

      if (formData.apiOpt.filter) {
        const filterOpt = formData.apiOpt.filter;
        let valForFilter = "";

        if (filterOpt.method === "id") {
          const searchForms = listForms.value.filter(
            (f) => f.id === parseInt(filterOpt.search_value)
          );

          valForFilter =
            valueForm.value[
              searchForms.length > 0
                ? searchForms[0].name
                    .toLowerCase()
                    .replace(/[^a-z0-9]+/g, "_")
                    .replace(/^_|_$/g, "")
                : ""
            ] || "";
        } else if (filterOpt.method === "value") {
          const selectedOption = formData.options.find(
            (option) =>
              option.id ===
              valueForm.value[
                filterOpt.field
                  .toLowerCase()
                  .replace(/[^a-z0-9]+/g, "_")
                  .replace(/^_|_$/g, "")
              ]
          );
          valForFilter = selectedOption ? selectedOption.value : "";
        }

        if (!valForFilter && !typed) {
          $q.notify({
            type: "warning",
            message: `Please input a value for ${
              filterOpt.field ?? formData.name
            } before filtering.`,
          });
        }

        if (valForFilter) {
          data = data.filter((item) =>
            String(item[filterOpt.search_by] ?? "").includes(valForFilter)
          );
        }

        if (typed) {
          data = data.filter((item) =>
            String(item[labelKey] ?? "")
              .toLowerCase()
              .includes(typed)
          );
        }
      }

      formData.options = data;
      update();
    })
    .catch((error) => {
      console.error("Error fetching data for select API:", error);
      abort();
    });
};

watch(
  () => props.modelValue,
  (newVal) => {
    if (newVal) valueForm.value = newVal;
  },
  { deep: true }
);

watch(
  valueForm,
  (newVal) => {
    emit("update:modelValue", newVal);
  },
  { deep: true }
);
</script>
