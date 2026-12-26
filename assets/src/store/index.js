import { createStore } from 'easy-peasy';
import rolesModel from './rolesModel';
import capabilitiesModel from './capabilitiesModel';
import matrixModel from './matrixModel';
import attributionModel from './attributionModel';
import auditModel from './auditModel';
import rulesModel from './rulesModel';
import settingsModel from './settingsModel';
import lifecycleModel from './lifecycleModel';

const storeModel = {
	roles: rolesModel,
	capabilities: capabilitiesModel,
	matrix: matrixModel,
	attribution: attributionModel,
	audit: auditModel,
	rules: rulesModel,
	settings: settingsModel,
	lifecycle: lifecycleModel,
};

const store = createStore(storeModel);

export default store;
