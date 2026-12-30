const preset = require('jest-expo/jest-preset');
const selectorModules = 'css-select|css-what|domutils|domhandler|dom-serializer|domelementtype|entities|boolbase|nth-check';
module.exports = {
  preset: 'jest-expo',
  transformIgnorePatterns: preset.transformIgnorePatterns.map(pattern => pattern.replace('/node_modules/', `/node_modules/(?!(?:${selectorModules})/)`)),
  testMatch: ['<rootDir>/native.test.jsx'],
  maxWorkers: 1,
  testTimeout: Number(process.env.JEST_TIMEOUT_MS),
};
