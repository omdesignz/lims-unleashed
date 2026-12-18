export const catalogProps = {
  record: { type: Object, default: () => ({ data: [], meta: {} }) },
  fields: { type: Array, default: () => [] },
  model: String,
  abilities: { type: Array, default: () => [] },
  query: { type: Object, default: () => ({}) },
  slideOverEdit: { type: Boolean, default: false },
  openCreate: { type: Boolean, default: false },
  initialRecord: { type: Object, default: null },
};
