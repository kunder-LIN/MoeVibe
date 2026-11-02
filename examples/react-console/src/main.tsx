import React from 'react';
import { createRoot } from 'react-dom/client';
import { SiteBridgeProvider } from '@moevibe/site-bridge-react';
import { App } from './App';
import './styles.css';
createRoot(document.getElementById('root')!).render(<React.StrictMode><SiteBridgeProvider><App /></SiteBridgeProvider></React.StrictMode>);
