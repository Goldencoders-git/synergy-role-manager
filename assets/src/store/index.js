import { createStore } from 'easy-peasy';
import rolesModel from './rolesModel';
import capabilitiesModel from './capabilitiesModel';
import matrixModel from './matrixModel';
import attributionModel from './attributionModel';
import auditModel from './auditModel';
import rulesModel from './rulesModel';
import settingsModel from './settingsModel';

const storeModel = {
	roles: rolesModel,
	capabilities: capabilitiesModel,
	matrix: matrixModel,
	attribution: attributionModel,
	audit: auditModel,
	rules: rulesModel,
	settings: settingsModel,
};

const store = createStore(storeModel);

export default store;
