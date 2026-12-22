// Starts the mock WordPress site (tests/mock-wp.mjs) and prints its origin; stays up until killed.
// usage: node tests/mock-serve.mjs [t19]   (t19 = also serve the twentynineteen-like multi-slot posts)
import { startMockWp } from './mock-wp.mjs';
const wp = await startMockWp({ t19: process.argv[2] === 't19' });
console.log(wp.origin);
