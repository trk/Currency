import path from 'node:path';
import { fileURLToPath } from 'node:url';

const rootDir = fileURLToPath(new URL('.', import.meta.url));

export default {
	resolve: {
		alias: [
			{
				find: '@pw/react/core',
				replacement: path.resolve(rootDir, 'tests/ts/stubs/reactCoreStub.ts'),
			},
			{
				find: /^@pw\/react\/(.+)$/,
				replacement: path.resolve(rootDir, '../React/resources/ts/sdk/$1.ts'),
			},
			{
				find: '@pw/react',
				replacement: path.resolve(rootDir, '../React/resources/ts/sdk/index.ts'),
			},
			{
				find: '@',
				replacement: path.resolve(rootDir, 'resources/ts'),
			},
		],
	},
	test: {
		environment: 'node',
		include: ['tests/ts/**/*.test.ts'],
	},
};
